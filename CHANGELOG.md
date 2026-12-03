# Changelog

## [2.10.0] - 2026-12-03

### Neu
- **Suchanfragen für das Embedding vorbereiten** (Einstellungen › Abruf, Standard: automatisch): Für Qwen3-Embedding, multilingual-e5, nomic-embed-text und mxbai-embed-large bekommen Suchanfragen die vom Modell erwartete Anweisung bzw. das Präfix. Kurze Fragen finden so die Inhalte, die sie beantworten, statt Seiten mit ähnlichen Fragen. Kein Reindex nötig.
- **Gültigkeit gecachter Antworten** (Standard 14 Tage): Ältere Antworten werden nicht mehr ausgeliefert und beim nächsten Speichern entfernt. Fragen mit Zeitbezug (heute, nächste, aktuell, wann …) und Ein-/Zweiwort-Fragen werden nicht gecacht, auch nicht beim FAQ-Vorcaching.
- **Titel-Zusatz aus Spalte** für YForm-Tabellen: hängt z. B. den Kreis an den Titel an („Spielbericht (Kreis Essen)“), Relationsfelder werden aufgelöst. Danach die Tabelle neu indexieren.
- Kontextabschnitte: Auswahl „6“ im RAG-Abruf.

### Verbessert
- **Vergangene Termine** werden im Kontext als „(vorbei)“ markiert, auch Tagesangaben ohne Jahr (das Jahr kommt aus dem Stand-Datum des Eintrags). Die KI nennt sie nicht mehr als nächste Termine.
- **Ansprechpartner-Suche**: Kontakte werden nur noch bei Fragen nach Personen oder Zuständigkeiten ergänzt und nur, wenn der Suchbegriff im Namen bzw. in der Funktion steht. Bisher landeten bei allgemeinen Fragen oft zufällige Kontakte im Kontext.
- Kontextabschnitte ohne nennenswerten Text (nur Links oder Überschriften) werden übersprungen.
- Die KI sieht den Titel jeder Quelle und darf ihn nennen; interne Bezeichnungen („Dokument 3“, „[Bereich: …]“) werden aus Antworten entfernt.
- Links, die nicht im Kontext stehen, werden aus Antworten entfernt (der Linktext bleibt). Modelle haben bisher gelegentlich URLs erfunden.
- **Suche**: zusammengeschriebene Begriffe ohne Treffer werden in zwei bekannte Wörter geteilt („kreissolingen“ → „kreis solingen“).
- Prompt-Regeln für Zuständigkeiten, Ein-Wort-Fragen und vergangene Termine geschärft.

### Hinweis
- Beim Update wird der Antwort-Cache geleert, weil sich die Suchanfragen für das Embedding geändert haben.

## [2.9.0] - 2026-12-03

### Neu
- **Verstöße an upkeep melden** (Einstellungen › Zugriff, Standard an, upkeep ab 3.0): Code- und Prompt-Injection sowie Spam zählen als mittlere Verstöße (Sperre erst bei Wiederholung), das Gesprächsende nach wiederholten Angriffen als schwerer. Überschrittene Anfragebremse (Session) und Anfragen von gesperrten IPs/Browserkennungen werden nur protokolliert, die IP-weite Anfragebremse zählt als mittlerer Verstoß. Gesperrte Besucher können sich in upkeep per ALTCHA selbst entsperren; angemeldete Backend-Nutzer werden nie gesperrt.
- **KI-Einschätzung von Missbrauch** (Standard: nur protokollieren): Die KI markiert eindeutig missbräuchliche Nachrichten (Umgehen der Anweisungen, Beleidigungen, Spam, rechtswidrige Inhalte) und antwortet mit einer kurzen Ablehnung. Die Markierung wird entfernt, auch im Stream, und je nach Einstellung protokolliert oder wie ein mittlerer Verstoß gezählt. Gemeldet wird nur die IP der Anfrage selbst. Markierte Antworten werden nicht gecacht, Statistik-Status `chat_flagged`.

### Verbessert
- Client-IP hinter Proxy oder CDN: Mit upkeep ab 3.2 nutzen Anfragebremse, IP-Sperrliste, IP-Testmodus und Protokoll die echte Besucher-IP statt der des Proxys.
- Erkannte Angriffe sperrten bisher sofort beim ersten Treffer für eine Stunde, ohne Selbst-Entsperrung. Jetzt entscheidet upkeep anhand der Schwere.

## [2.8.0] - 2026-12-03

### Neu
- **Bots vom Chat ausschließen** (Einstellungen › Zugriff, Sicherheits-Limits, Standard an): Anfragen ohne Browserkennung oder von bekannten Bots, Crawlern und Werkzeugen (Suchmaschinen- und KI-Crawler, Headless-Browser, curl, wget, Python …) bekommen eine leere Antwort – keine KI-Anfrage, keine Suche, kein Statistik-Eintrag. Angemeldete Backend-Nutzer und freigegebene Test-IPs sind ausgenommen.
- **Gesperrte IPs** (einzeln oder als CIDR-Bereich, IPv4 und IPv6) und **gesperrte Browserkennungen** (Textstücke) für Crawler, die sich als normaler Browser ausgeben.

### Verbessert
- Die Anfragebremse zählt zusätzlich je IP über alle Sessions (3-fache Grenze). Clients ohne Cookies bekamen bisher bei jeder Anfrage eine neue Session und erreichten die Grenze nie.
- Statistik-Tabelle: Index auf Status und Zeitpunkt für Auswertungen nach Zeitraum.

### Behoben
- **Indexierung per Cronjob**: Artikel mit Modulen, die `rex::getRequest()` nutzen, brachen im Cronjob mit „The request object is not available in cli“ ab und fehlten im Index. Beim Rendern steht jetzt ein Request auf die Artikel-URL bereit.
- **Embeddings scheiterten an ungültigen Zeichen** („JSON encoding failed: Malformed UTF-8 characters“, z. B. aus PDF-Text): ungültige Bytes werden ersetzt statt den ganzen Text zu verwerfen (OpenAI-kompatibel, Gemini, Cloudflare).

## [2.7.1] - 2026-10-14

### Verbessert
- **Tippfehler-Korrektur kennt Umschreibungen ohne Umlaute**: „Geschaeftsstelle“, „Muelheim“, „Duesseldorf“, „Schiedsrichterpruefung“ finden die Inhalte mit ä/ö/ü/ß (ae/oe/ue/ss gelten beim Vergleich als gleich).
- Landet die Korrektur auf einer seltenen Schreibweise, die selbst als Tippfehler in Texten steht („Geschaeftstelle“ → „Geschäftstelle“), geht sie zur viel häufigeren weiter („Geschäftsstelle“).

## [2.7.0] - 2026-10-14

### Neu
- **Tippfehler-Korrektur in der Suche** (ohne KI): Wörter, die auf der Website nirgends vorkommen, werden gegen den Wortschatz der Website geprüft – Titel und Inhalte des Index (Inhaltswörter ab zwei Vorkommen), nur die öffentlich durchsuchbaren Typen – und durch das nächste bekannte Wort ersetzt: Abstand 1, ab 8 Zeichen 2, Buchstabendreher („Kemepn“ → „Kempen“) zählen als ein Fehler, bei Gleichstand das häufigere Wort. Lange Wörter, die zwar vorkommen, aber mindestens 30-mal seltener als ein fast gleiches sind (Tippfehler in Texten: „Geschäftstelle“ neben „Geschäftsstelle“), werden ebenfalls korrigiert. Füllwörter, Zahlen und kurze Wörter bleiben unverändert, Namen ebenso („Meier“/„Meyer“).
- Die Korrektur greift auch, wenn die falsch geschriebene Anfrage zufällig ein paar Treffer hat. Findet die korrigierte Anfrage etwas, zeigt die Suche „Ergebnisse für „…““ und den Link „Stattdessen nach „…“ suchen“ (`exact: true`, neue Übersetzungen `search_corrected`, `search_corrected_original`). Statistik-Status `search_corrected` – zählt nicht als Suche ohne Ergebnis.
- Wortschatz zwischengespeichert im Cache des AddOns, neu aufgebaut, sobald sich der Index ändert.

### Verbessert
- **Links unter KI-Antworten**: Treffer, deren Titel die Frage trifft (Name einer Person, Seitenname), stehen jetzt vorn – auch bei geringerer Ähnlichkeit. Vorher gewann z. B. bei „Was macht Palapies-Ziehn?“ eine News, die die Person nur als Pressekontakt nennt, gegen den Eintrag der Person selbst.

## [2.6.1] - 2026-10-12

### Behoben
- **Filter zeigten Treffer an, die es nicht gab** (z. B. „Ansprechpersonen der Kreise (3)“ → „Keine Treffer“): Die Zahlen zählten jede passende Datenbankzeile – auch solche, die die Bewertung danach aussortiert – und keine Treffer der erweiterten Suche (Vektor). Jetzt werden sie aus genau der Trefferliste gebildet, die angezeigt wird; erst danach greift der gewählte Typ/Bereich. Zahl am Filter = Zahl der Treffer.
- **Nach einer Weile Suchen kam nichts mehr**: Die Anfragebremse (`rate_limit`, Standard 10 je Minute) galt auch für die schnelle Suche beim Tippen und Filtern – Tippen, Enter, Filterwechsel und Zusammenstellung verbrauchten das Kontingent, danach antwortete der Server eine Minute lang nur „Zu viele Anfragen“ (leere Liste, Tippen ohne Wirkung). Die schnelle Suche hat jetzt ein eigenes Kontingent (6-fach, mindestens 60 je Minute); KI-Antworten und erweiterte Suche zählen weiter wie bisher. Greift die Bremse doch, bleiben die Treffer stehen und ein Hinweis erscheint darüber.

## [2.6.0] - 2026-10-12

### Neu
- **Vorschläge bei leerer Suche**: Gibt die Website in `window.AiSearchConfig.startGroups` Gruppen mit Links mit (`[{ title, items: [{ title, text, url, icon }] }]`, `icon` = eigenes SVG/HTML der Website), zeigt das Such-Fenster sie, solange nichts eingetippt ist – z. B. Schnellzugriff, neueste News, neue Downloads. Tippen ersetzt sie durch die Treffer, Leeren holt sie zurück. Ohne Angabe bleibt der Hinweis „Starte mit einem Suchbegriff oder einer Frage.“ (jetzt übersetzbar: `search_start`).

### Verbessert
- **Strg/⌘+K schaltet um**: öffnet das Such-Fenster bzw. schließt es, wenn es offen ist (vorher nur öffnen).
- **Leere Bereiche ohne Platz**: Filterleiste, Aktionen und Antwortbereich nehmen keinen Raum ein, solange sie leer sind (vorher stand z. B. eine leere graue Filterleiste unter dem Suchfeld).
- Erneutes Öffnen mit leerem Feld zeigt den Startzustand statt der alten Treffer.

## [2.5.2] - 2026-10-12

### Behoben
- **PDF-Viewer auch für PDFs aus YForm-Tabellen**: Der Viewer-Dialog (2.5.0) öffnete sich nur für Treffer vom Typ `mediapool_pdf`. PDFs aus Download-Tabellen (YForm-Profil mit Feld-Modus „Dokument (Text aus PDF)“) kamen als normaler Link. Jetzt öffnet jeder Treffer, der auf eine PDF-Datei derselben Website zeigt, im Viewer; PDFs auf fremden Servern bleiben normale Links.

## [2.5.1] - 2026-10-12

### Behoben
- **Fragen ohne passende Inhalte fehlten in der Statistik**: Fand die KI im Index nicht genug Material, antwortete sie „Dazu habe ich … keine verlässlichen Informationen“ – ohne Statistik-Eintrag. Diese Fragen zählen jetzt mit Status `chat_no_context` und erscheinen unter „Ohne Ergebnis“; genau sie zeigen, welche Inhalte auf der Website fehlen.

## [2.5.0] - 2026-10-12

### Neu
- **PDF-Treffer im Viewer-Dialog**: Ist das AddOn `pdfout` installiert, öffnen PDF-Dokumente aus der Suche (Typ `mediapool_pdf`) in einem eigenen Dialog über der Suche statt in einem neuen Tab. Die Seiten zeichnet PDF.js aus pdfout direkt als Canvas – ohne iframe, daher zuverlässiges Scrollen und Zoomen auch auf iPhone/iPad. Mit Seitenanzeige, Vergrößern/Verkleinern, Herunterladen, Schließen (auch Esc). Seiten werden erst nahe am sichtbaren Bereich gezeichnet und weit entfernte wieder freigegeben (Speichergrenzen von iOS). Skript `assets/ai-pdf-viewer.js` lädt erst beim ersten PDF-Klick; Texte in `assets/i18n/*.json` (`pdf_*`). Ohne pdfout bleibt alles wie bisher.

## [2.4.6] - 2026-10-12

### Behoben
- **Übersetzungen der Widgets auf Unterseiten**: `ai-i18n.js` lud die Texte über die relative Adresse `index.php?rex-api-call=…` – auf Seiten wie `/service/suche/` ergab das `/service/suche/index.php?…` (404, Texte nur als Rückfalltext). Die Adresse wird jetzt aus der Adresse des Skripts gebildet (funktioniert auch in Unterordnern).

## [2.4.5] - 2026-10-12

### Behoben
- **FAQ-Vorcaching bei KI nur im Such-Fenster**: Der Vorrat (Backend-Knopf, `ai_chat:faq-warmup`, nach Neuindizierung) fragte immer im Bereich „frontend“ (Chat-Widget) an. Bei Profilen mit ausgeschaltetem Chat-Widget, aber KI-Antworten im Such-Fenster, kam dort keine Antwort – der Vorrat blieb leer („übersprungen: 12“). Jetzt wird über den Bereich gefragt, in dem das Profil antwortet; vorhandene Antworten werden weiter übersprungen.

## [2.4.4] - 2026-10-12

### Behoben
- **Such-Fenster: Filter verschwanden beim Wechseln**: Nach einer erweiterten Suche (Enter/„Suchen“, mit Vektoren) zeigten die Filter deren Trefferzahlen, ein Klick auf einen Filter suchte aber ohne Vektoren. Fand die einfache Suche dort nichts, verschwand die ganze Filterleiste samt „Alle“ – die Suche war leer und man kam nicht zurück. Filter suchen jetzt in derselben Art wie die Suche davor; liefert ein aktiver Filter nichts, bleibt die Filterleiste stehen.
- Angeklickter Filter wird sofort als aktiv angezeigt, nicht erst nach der Antwort.

### Verbessert
- Such-Fenster: „Schließen“ als deutliches X rechts in der Kopfzeile (mit Beschriftung für Screenreader); „Eingabe löschen“ als kleines umkreistes × im Feld – die beiden sind nicht mehr zu verwechseln.

## [2.4.3] - 2026-10-12

### Neu
- **Such-Fenster, Modus „Per Button“: Fragezeichen startet die KI**: Endet die Eingabe mit „?“, ist die Frage erkennbar fertig – die KI-Antwort startet nach der Tipp-Pause wie nach Klick auf „Frag die KI“ (einmal je Frage). Ohne Fragezeichen bleibt es bei der schnellen Suche und dem Knopf.

## [2.4.2] - 2026-10-12

### Neu
- **Such-Fenster: KI-Antwort erscheint während sie geschrieben wird (Streaming)**: Ist „Streaming“ in den Einstellungen aktiv, kommt die Antwort im Such-Fenster wie im Chat-Widget schrittweise – der erste Satz ist nach kurzer Zeit zu sehen statt der ganzen Antwort erst nach mehreren Sekunden; am Ende ersetzt die formatierte Antwort den Rohtext. Ohne Streaming wie bisher.

### Behoben
- **YForm-Mappings lassen sich wieder löschen** (#7): Der Link „Löschen“ in der Liste enthielt kein CSRF-Token – die Seite meldete „CSRF-Token ungültig“.

## [2.4.1] - 2026-10-12

### Behoben
- **Erweiterte Suche und KI-Kontext auf MariaDB mit Vektor-Index ~35× schneller**: MariaDB nutzt den `VECTOR INDEX` nur für `ORDER BY VEC_DISTANCE_… LIMIT n` ohne weitere Bedingungen. Mit dem Scope-/Profil-Filter in derselben Abfrage berechnete sie die Distanz für jede Zeile (gemessen: ~18.000 Einträge, 4096 Dimensionen – 13,5 s je Suche mit Enter/„Suchen“ und je KI-Antwort). Jetzt zuerst die nächsten Nachbarn über den Index, danach der Filter (0,4 s, gleiche Top-20). Bleiben nach dem Filtern weniger als 40 Kandidaten (sehr enger Filter), folgt die bisherige gefilterte Abfrage. Gilt für die native Vektorsuche und die Hybrid-Suche (RRF).

## [2.4.0] - 2026-10-12

### Neu
- **KI im Such-Fenster nur per Button** (Profile → „KI-Antwort starten“): „Per Button ‚Frag die KI‘“ – beim Tippen läuft nur die schnelle Suche; die KI-Antwort (und die Zusammenstellung über die Bereiche) startet erst nach Klick auf „Frag die KI“, mit dem aktuellen Feldinhalt. Vorher löste schon das Tippen einer Frage KI-Anfragen aus – bei jedem neuen Wort eine weitere, halbfertige Fragen inklusive, mit spürbarer Last auf dem KI-Server. Standard bleibt „Automatisch beim Tippen“ (bisheriges Verhalten).
- **Such-Fenster: Eingabe löschen und Schließen**: Knopf „×“ im Suchfeld (das eingebaute „x“ von `type=search` fehlt auf vielen Handys) und „Schließen“ – auf dem Handy gab es weder Esc-Taste noch genug Hintergrund zum Antippen.
- **Such-Fenster: Rückmeldung während der Suche**: Fortschrittsbalken unter der Kopfzeile ab dem ersten Tastendruck, Treffer werden während der Suche abgeblendet, Statusmeldung für Screenreader („Suche läuft …“). Vorher wirkte die Suche in der Tipp-Pause und bei langsamer Antwort, als passiere nichts.

### Verbessert
- Noch laufende Suchanfragen werden beim Weitertippen abgebrochen (AbortController) statt sich zu stauen.
- „Frag die KI“ ist während der Antwort gesperrt; nach einer Antwort verschwindet der Knopf bis zur nächsten Eingabe, nach einem Fehler lässt sich erneut fragen.
- Schmale Handys: „Suchen“ ausgeblendet (gesucht wird beim Tippen, die Tastatur hat eine Suchtaste) – mehr Platz für das Suchfeld.

## [2.3.0] - 2026-10-11

### Neu
- **YForm: Dokumente durchsuchbar (Feld-Modus „Dokument (Text aus PDF)“)**: In einem YForm-Profil lässt sich ein Medienfeld (be_media, auch mehrere Dateien) als Dokument zuordnen – der Text der PDF-Dateien gehört dann zum Datensatz. Eine Download-Tabelle wird so mit Bezeichnung, Beschreibung und Dokumentinhalt in einem Treffer durchsuchbar, neue Downloads kommen automatisch dazu, offline geschaltete fallen heraus (Status-Feld). Bisher ging das nur über eine feste Liste einzelner PDFs. Höchstens 60.000 Zeichen Dokumenttext je Datensatz.
- **Abgleich entfernt verwaiste Einträge**: Der inkrementelle Abgleich (Cronjob „inkrementell“) las nur neue/geänderte Inhalte ein – gelöschte Seiten, offline gestellte Datensätze und entfernte Quellen blieben bis zur nächsten vollständigen Neuindizierung in Suche und KI. Nach einem vollständigen Durchlauf werden sie jetzt entfernt. Neuer Befehl `ai_chat:sync`.
- **URL-Template mit Spaltenwerten**: Platzhalter `{field:spalte}`, z. B. `/media/{field:file}` für einen Link direkt auf die Datei.
- **FAQ-Vorcaching nach Neuindizierung**: Eine vollständige Neuindizierung (Konsole, Cronjob „vollständig“) leert den Antwort-Cache – die vorbereiteten FAQ-Antworten waren danach weg, bis jemand im Backend den Knopf drückte. Sie werden jetzt im Anschluss automatisch neu erzeugt. Neuer Befehl `ai_chat:faq-warmup` (z. B. nach Deployments).
- **Trigger mit mehreren Stichwörtern**: Ein Trigger reagiert auf mehrere, durch Komma getrennte Stichwörter. Ein Stichwort trifft am Wortanfang (vorher irgendwo im Wort – „Kreis“ zündete auch bei „Fußballkreis“), `*` davor erlaubt Treffer mitten im Wort. Bestehende Trigger mit einem Stichwort funktionieren weiter.
- **KI im Such-Fenster – drei Modi je Profil** (Profile → „KI im Such-Fenster“):
  - **Nur Suche**: Trefferliste ohne KI – keine Antwort, keine Zusammenstellung, kein „Frag die KI“. Der Server lehnt KI-Aufrufe aus dem Such-Fenster dann ab.
  - **Suche + KI-Antwort**: wie bisher – bei Fragen erscheint über den Treffern eine KI-Antwort.
  - **Suche + Chat im Such-Fenster**: unter der Antwort ein Eingabefeld für Nachfragen; das Gespräch läuft mit Verlauf direkt im Fenster weiter (gleiches `history`-Format wie das Chat-Widget). Eine neue Suche beginnt ein neues Gespräch.
  - „Automatisch“ (Standard, auch für bestehende Profile) verhält sich wie bisher: Antwort nur, wenn der Chat des Profils aktiv ist.
  - KI-Aufrufe aus dem Such-Fenster hängen jetzt an dieser Einstellung (und an „Suche aktiv“), nicht mehr am Chat-Widget – Suche + Antwort/Chat geht also auch ohne eingeblendeten Chat.
  - Im Frontend gibt boot.php den Modus als `window.AiSearchConfig.aiMode` mit; per JS lässt er sich mit `AiSearch.openWithQuery(text, { aiMode: 'chat' })` überschreiben.

### Behoben
- **KI sprach von „Kontext“ und „DOKUMENT 1“**: Antworten enthielten Sätze wie „im vorliegenden Kontext nicht enthalten“ oder „[Bereich: DOKUMENT 1]“ – der Besucher sieht diesen Kontext nicht. Neue Regel: nie von Kontext/Dokumenten sprechen, keine Nummerierungen übernehmen; fehlt die Antwort, freundlich sagen, dass auf der Website nichts Genaues zu finden ist, und eine Anlaufstelle aus dem Kontext nennen.
- **Alte Meldungen als aktueller Stand**: Ältere News (z. B. „Geschäftsstelle wegen Corona geschlossen“, 2021) landeten gleichrangig im Kontext, die KI gab sie als aktuell aus („Ist jetzt jemand da?“ → „im mobilen Arbeiten“). Datierte Abschnitte (alles außer Seiten) tragen jetzt „Stand: TT.MM.JJJJ“ im Kontext, verlieren ab einem Jahr Alter je Jahr 7 % (höchstens 30 %), nennen sie nur vergangene Termine, weitere 20 %. Neue Prompt-Regel: datierte Meldungen beschreiben ihren damaligen Stand, Fragen nach „jetzt/heute“ mit dem Zeit-Kontext beantworten. Alte Meldungen erscheinen nicht mehr als Link.
- **Füllwörter als Suchbegriff**: „jetzt“, „heute“, „gerade“, „jemand“ usw. zählten bei der Link-Auswahl – „Jetzt bewerben …“ landete unter „Ist jetzt jemand da?“. Jetzt Stoppwörter.
- **KI fand Seiten nicht (Retrieval ohne native Vektor-Datenbank)**: Ohne MariaDB-Vektorunterstützung (z. B. MariaDB 10.x) verglich die Suche nur die ersten `rag_candidate_limit` Index-Zeilen nach ID. Bei vielen Einträgen (z. B. News, die beim Neuaufbau zuerst eingelesen werden) kamen später eingelesene Seiten – Kontakt-, Kreis-, Ansprechpartner-Seiten – nie in den Vergleich. Jetzt werden zuerst die per Volltext passendsten Abschnitte geprüft, danach der Rest bis zum Limit; Embeddings blockweise, nur die besten Treffer bleiben im Speicher.
- **Stichwort-Ergänzung verdrängte gute Treffer**: Die Volltext-Ergänzung des Kontexts sortierte nach Datum (beliebige neue Beiträge mit irgendeinem Wort der Frage) und ersetzte alle Vektor-Treffer unter 0,6 – bei vielen Embedding-Modellen also fast alle. Jetzt nach Relevanz (Titel-Treffer zählen dreifach, Mindestabdeckung der Suchwörter), je Quelle der passendste Abschnitt, „guter“ Vektor-Treffer relativ zum besten.
- **Sichtbares „\n\n“ vor „Links:“**: Zwei Ersetzungen in einfachen Anführungszeichen fügten ein wörtliches `\n` statt Zeilenumbrüchen ein.
- **Trigger-Antworten verwiesen auf „den nächsten Abschnitt“**: Bei einem Trigger-Treffer sollte die KI nur schreiben, dass die Details im Anschluss folgen – Antworten wie „Die Adresse folgt im nächsten Abschnitt“. Die KI bekommt den (geprüften) Trigger-Inhalt jetzt mit und beantwortet die Frage direkt damit; der Inhalt erscheint weiter unverändert darunter.
- **Links ohne Bezug zur Frage**: Wörter, die in jedem Kontext-Treffer vorkommen (Name der Organisation, „Verband“ …), zählten als Bezug zur Frage – jeder Treffer wurde verlinkt. Sie werden für die Link-Auswahl jetzt ignoriert.
- **Prompt-Regeln je Provider auseinandergelaufen**: OpenAI-kompatibel, Gemini, Cloudflare und AI Platform hatten je eine eigene Kopie der Kontext-Regeln und der „nicht gefunden“-Anweisung (OpenAI-kompatibel z.B. „frage ggf. nach weiteren Details“). Die Regeln stehen jetzt einmal in `PromptBuilder::contextRules()` / `notFoundInstruction()` und gelten für alle Provider gleich.
- **YForm-Datensätze verschwanden beim Speichern aus dem Index**: Die Live-Neuindexierung (`YFORM_DATA_UPDATED`) las den Datensatz aus dem Instanz-Cache von YForm. Dort lag zu diesem Zeitpunkt oft ein Teilergebnis (z. B. aus der URL-Erzeugung des URL-AddOns mit Spalten-Aliasen wie `data_segment_part_1`) – Titel und Text fehlten, es gab „Undefined array key“-Warnungen und der Eintrag wurde leer gelesen und aus dem Index entfernt. Der Datensatz wird jetzt frisch aus der Datenbank geladen.
- **Such-Fenster: lange Titel ragten heraus**: Lange Dateinamen, Adressen oder Wörter ohne Leerzeichen im Treffertitel (ein `inline-flex`-Container ohne Umbruch) machten das Fenster breiter als den Bildschirm, es ließ sich seitlich scrollen. Titel, Auszüge, Kennzeichen und Filter brechen jetzt um, das Fenster scrollt nur noch senkrecht.
- **Such-Fenster: Passwort-Manager boten Zugangsdaten an**: Safari/Passwörter, 1Password & Co. hielten das Suchfeld für ein Benutzername-Feld. Das Feld heißt jetzt `search`, hat `role="searchbox"`, `enterkeyhint="search"` und die Ignorier-Attribute der gängigen Passwort-Manager.

### Geändert
- **Such-Fenster: immer nur ein Filter aktiv**: Ein Klick auf einen Filter (Typ oder Bereich) ersetzt den bisherigen, ein erneuter Klick hebt ihn auf, „Alle“ setzt zurück. Wer Filter kombinieren möchte, übergibt `filterMode: 'multi'` (z. B. `AiSearch.openWithQuery(text, { filterMode: 'multi' })`). Die Filter melden ihren Zustand per `aria-pressed`.

## [2.2.2] - 2026-10-11

### Behoben
- **Stemming bei ß und Umlauten**: Der Snowball-Stemmer schreibt ß als „ss“ und ä/ö/ü als a/o/u („Fußballvereine“ → „fussballverein“). Der Stamm passte deshalb nie auf den Inhalt („Fußballverein“) – Stemming lief bei deutschen Wörtern mit ß/Umlaut ins Leere. Der Stamm wird jetzt in der Schreibweise des Suchbegriffs verwendet („fußballverein“, „schiedsrichterprüf“), der Snowball-Stamm zusätzlich als Alternative (findet „Haus“ zu „Häuser“ und Adressen wie `/fussballvereine/`). Ändert der Stemmer nur die Schreibweise („Fußball“ → „fussball“), dient der Stamm nur noch als Alternative.

## [2.2.1] - 2026-10-11

### Behoben
- **Builder-Inhalte im Index**: Felder des Builders (früher „Content Builder“) mit Altdaten-Modus enthalten je Datensatz HTML oder Bausteine-JSON. Im Modus „html“ (und „auto“) wird Bausteine-JSON jetzt erkannt und als Text gelesen statt roh indexiert; im Builder-Modus wird altes HTML ohne Tags übernommen.
- **Keine Technik im Text**: Slice-ID, Elementtyp und Gestaltungs-Einstellungen (Layout, Abschnitt, Container, Stil, Spalten …) landen nicht mehr im Index – nur die Inhalte, auch aus verschachtelten Elementen (Spalten).

### Geändert
- Bezeichnung des Modus im Profil: „Builder (Bausteine, auch mit altem HTML)“ statt „Content Builder JSON“ (Schlüssel `content_builder` bleibt).

## [2.2.0] - 2026-09-14

### Hinzugefügt
- **Paginierte Suchseite als eigenständiges Modul**: neben dem bestehenden
  Spotlight-Suchfenster gibt es jetzt ein REDAXO-Modul „AI Chat Suchseite" für
  eine klassische, serverseitig gerenderte Ergebnisseite mit eigener,
  teilbarer URL (Paginierung, Typ-/Bereichs-Filter, Datumsfilter, alles über
  GET-Parameter). Nutzt einen eigenen, schlanken Zugriffspfad
  (`ChatQueryService::searchPaginated()`) statt des vollen Chat-Guard-Stacks -
  nur Rate-Limit und Spam-/Nonsense-Erkennung, keine für reine Keyword-Suchen
  unpassenden Prüfungen (Datenschutz-/Prompt-Injection-Guard). Styling über
  CSS-Variablen oder durch Kopieren der mitgelieferten Fragments ins eigene
  Projekt.
- **Bildvorschauen in den Suchergebnissen** (Spotlight-Fenster und neue
  Suchseite): PDF-Treffer zeigen ein Erstseiten-Thumbnail (nutzt das
  `pdfout`-Addon, sofern installiert - ohne pdfout einfach kein Bild, keine
  Fehlermeldung), Artikel zeigen ihr Titelbild über ein neu konfigurierbares
  Metainfo-/Artikelfeld (Einstellungen → Chunking & Cache), z. B. das von
  yrewrite mitgebrachte `yrewrite_image`. Beide Quellen laufen über denselben
  Media-Manager-Type - dessen PDF-Effekt ist bei normalen Bildern ein reines
  No-Op, ein einziger Type reicht für beide Fälle.
- **Erweiterte Suche jetzt pro Profil abschaltbar**: neuer Schalter „Erweiterte
  Suche (Vektorsuche)" auf der Profil-Seite - Standard: an (unverändertes
  Verhalten für bestehende Profile). Betrifft nur den zusätzlichen
  KI-Aufruf bei explizitem Suchen, nicht die normale Keyword-Suche beim
  Tippen.
- **Datumsfilter für die erweiterte Suche**: neue `date_from`/`date_to`-Filter
  (bisher nur auf der neuen paginierten Suchseite nutzbar) schränken die
  Trefferliste auf einen Zeitraum ein. Bei aktivem Datumsfilter wird die
  Vektorsuche bewusst übersprungen (ihr Rückgabeformat führt kein Datum, ein
  rein per Vektor gefundener Treffer außerhalb des Zeitraums ließe sich sonst
  nicht zuverlässig ausschließen) - die reine Keyword-Suche bleibt davon
  unberührt.
- **Deutsches Stemming in der Live-Suche**: Suchbegriffe werden jetzt zusätzlich
  zur Wortform auch als Wortstamm abgeglichen (`wamania/php-stemmer`,
  Snowball-„german“-Algorithmus), z. B. findet „Häuser" jetzt auch Seiten, die
  nur „Haus" enthalten. Der Stamm wird nur zur Anfragezeit gebildet - kein
  Reindex nötig, wirkt sofort auf den bestehenden Index. Ein reiner
  Stamm-Treffer zählt niedriger als ein exakter Wort-Treffer, damit exakte
  Treffer weiterhin vorne bleiben.
- **Erweiterte Suche mit echter Vektorsuche**: Live-Tippen bleibt wie bisher
  eine schnelle, reine Keyword-Suche ohne KI-Aufruf. Wird die Suche jedoch
  explizit abgeschickt (Enter oder Suchen-Button), ergänzt eine zusätzliche
  Vektorsuche (dieselbe Retrieval-Pipeline wie der Chat) thematisch verwandte,
  aber wortverschiedene Treffer, die eine reine SQL-Suche nie finden könnte.
  Beide Ergebnislisten werden per Reciprocal Rank Fusion zusammengeführt. Fällt
  der konfigurierte KI-Provider aus (falscher Key, Netzwerkfehler, Timeout),
  liefert die erweiterte Suche still die reinen Keyword-Treffer zurück, statt
  zu scheitern - die Suche bleibt dadurch weiterhin ohne KI-Provider nutzbar.
- **Automatische Bereinigung der Statistik-Tabelle**: alte Statistik-Einträge
  (`ai_chat_stats`) werden jetzt gelegentlich beim Schreiben automatisch
  entfernt, sobald sie älter als die konfigurierte Aufbewahrungsdauer sind
  (Standard: 90 Tage, einstellbar direkt auf der Statistik-Seite) - vorher
  wuchs die Tabelle unbegrenzt.
- **`docs/EXTENDING.md`**: alle vier eigenen Extension Points
  (`AI_CHAT_PROFILE_CANDIDATES`, `AI_CHAT_CONTENT_PROVIDERS`,
  `AI_CHAT_WIDGET_TRANSLATIONS`, `AI_CHAT_REGISTER_PROVIDERS`) sind jetzt an
  einer zentralen Stelle mit Subject, Parametern, Code-Beispiel und
  Fallstricken dokumentiert.
- **Theme-Editor: eigenständige Bubble-Farbe, Einblend-Animationen,
  Schatten-Editor, Hintergrund-Weichzeichner**. Die schwebende Chat-Bubble
  teilte sich bisher zwangsweise die Akzentfarbe mit Buttons/Links - hat jetzt
  ein eigenes Farbfeld (leer = folgt weiterhin der Akzentfarbe). Neue Auswahl
  "Einblend-Animation" beim Öffnen des Chats (Standard, Zoom, von unten
  einschieben, 3D-Flip), inklusive "Animation testen"-Button in der
  Live-Vorschau. Bubble- und Fenster-Schatten sind jetzt einzeln über Farbe
  (mit Alpha) + Intensitätsstufe (kein Schatten/leicht/mittel/stark)
  einstellbar statt fest im Widget-CSS verdrahtet. Neuer
  "Hintergrund-Weichzeichner"-Regler erzeugt einen Glassmorphism-Effekt
  (`backdrop-filter: blur(...)`), sichtbar sobald der Chat-Hintergrund
  zusätzlich transparent/teiltransparent eingestellt ist. Alle neuen Felder
  sind optional - bestehende Themes sehen ohne Änderung identisch aus.
- **Theme-Editor zeigt jetzt auch die Bubble selbst**: die Live-Vorschau läuft
  nicht mehr im permanent geöffneten Inline-Modus, sondern exakt wie im
  echten Frontend - als schwebende, unten rechts fixierte Bubble, die beim
  Scrollen durch das (jetzt deutlich längere) Formular an derselben
  Bildschirmposition bleibt und sich per Klick öffnen/schließen lässt. Bisher
  war die Bubble-Farbe im Editor nirgends zu sehen.
- **Theme-Editor neu gruppiert**: Felder sind jetzt nach sichtbarem Bereich
  sortiert (Akzentfarbe, Bubble, Chat-Fenster, Nachrichten, Eingabefeld)
  statt nach Feldtyp - deutlich übersichtlicher bei der inzwischen
  gewachsenen Anzahl an Einstellungen.

### Behoben
- **Suchergebnis-Datum zeigte den Indexierungszeitpunkt statt des echten
  Änderungsdatums der Quelle** - alle in einem Reindex-Lauf verarbeiteten
  Treffer erschienen dadurch mit demselben, irreführenden Datum. Artikel
  nutzen jetzt `rex_article::getUpdateDate()`, Medienpool-Dateien ihr
  tatsächliches Änderungsdatum aus dem Medienpool, Sitemap-URLs das
  `<lastmod>`-Element aus der ohnehin bereits geladenen Sitemap-XML (sofern
  vorhanden - sonst weiterhin der Indexierungszeitpunkt als Fallback).
  Nebeneffekt: der inkrementelle Reindex kann jetzt auch für Sitemap-URLs
  echte Änderungen erkennen, statt sie bei jedem Lauf blind neu zu
  verarbeiten. **Wirkt erst nach einer erneuten Indexierung.**
- **Aktive Typ-/Bereichs-Filter wurden von der erweiterten Suche wieder
  aufgeweicht**: die zusätzliche Vektorsuche durchsucht immer den gesamten
  Index und ignorierte dabei aktive Filter komplett - ein bereits
  gefilterter Treffer eines abgewählten Typs tauchte über die Vektorsuche
  trotzdem wieder auf, und die angezeigte Trefferzahl blieb ungefiltert.
  Der Typ-Filter wird jetzt auch auf neu von der Vektorsuche eingebrachte
  Treffer angewendet.

### Geändert
- **`StatisticsService` konsolidiert**: die bisher ungenutzte, unvollständige
  Service-Klasse übernimmt jetzt die komplette Statistik-Logik von
  `pages/statistics.php` (Profil-Filterung, Profil-Übersicht) - reines
  Refactoring ohne beabsichtigte Verhaltensänderung.
- **Statistik-Reset jetzt mit CSRF-Schutz auch in der Service-Methode**:
  `StatisticsService::resetStats()` verlangt jetzt ein gültiges CSRF-Token
  (vorher nur in `pages/statistics.php` selbst geprüft, die Service-Methode
  war ungenutzt und hätte den Schutz umgangen).
- **Statistik-Seite jetzt nur noch für Chat-Admins sichtbar**
  (`ai_chat[chatadmin]`), konsistent mit Profile/Themes/Einstellungen/Index -
  vorher für jeden mit allgemeinem Addon-Zugriff sichtbar.

## [2.2.0-beta4] - 2026-09-14

### Behoben
- **Quellen-Links fehlten in Chat-Antworten trotz aktivierter Einstellung**,
  wenn Backend und Frontend dieselbe Domain teilen (der Normalfall bei einer
  einzelnen yrewrite-Domain): `IndexerService::indexArticle()` speicherte
  `$article->getUrl()`, das ueber yrewrites `URL_REWRITE`-Extension-Point
  einen bewussten Kurzschluss durchlaeuft - liegt die aufzuloesende URL auf
  derselben Domain wie die aktuell aufgerufene, liefert yrewrite nur den
  relativen Pfad (z.B. `/impressum/`) statt der vollen URL. Da die
  Hintergrund-/Backend-Indexierung IMMER auf der einen Frontend-Domain der
  Installation laeuft, griff dieser Kurzschluss dort jedes Mal, und
  `ChatQueryService::collectDisplaySources()` verwirft jede URL ohne
  fuehrendes `http(s)://` komplett. Neue Methode `resolveArticleUrl()`
  erzwingt jetzt ueber `rex_yrewrite::getFullUrlByArticleId()` immer die
  volle, absolute Frontend-URL. **Nach diesem Update ist eine vollstaendige
  Reindizierung noetig**, damit bereits indexierte Artikel die korrigierte
  URL erhalten.

### Hinzugefügt
- **Struktur-Bereich-Auswahl zeigt Domain-Zugehörigkeit an**: ist eine
  Kategorie genau der Mountpoint (Startkategorie) einer konfigurierten
  yrewrite-Domain, erscheint das im Kategorie-Dropdown der Struktur-Bereiche
  jetzt als Badge direkt neben dem Kategorienamen - hilfreich bei mehreren
  Domains, um zu erkennen, welcher Teilbaum zu welcher Domain gehört. Rein
  informativ, keine Änderung an der Auswahl-/Indexierungslogik selbst.
- Struktur-Bereich-Kategorie-Auswahl nutzt jetzt `selectpicker` mit
  Live-Suche statt eines einfachen Dropdowns - deutlich praktischer bei
  vielen Kategorien.

## [2.2.0-beta3] - 2026-09-14

### Hinzugefügt
- **„Gesamte Struktur" als Struktur-Bereich wählbar**: ein Profil kann pro
  Struktur-Bereich statt eines konkreten Kategorie-Teilbaums jetzt auch „🌐
  Gesamte Struktur" wählen - erfasst jeden Artikel der Installation,
  unabhängig von seiner Position im Kategoriebaum (auch Artikel ganz ohne
  eigene Kategorie, z. B. Impressum/Datenschutz). Kann pro Profil nur in
  maximal einer Zeile gleichzeitig gewählt sein; eine erneute Auswahl in
  einer anderen Zeile setzt die vorherige automatisch zurück.
- **Online/Offline-Auswahl pro Struktur-Bereich**: jeder Struktur-Bereich
  (egal ob „Gesamte Struktur" oder eine konkrete Kategorie) hat jetzt eine
  eigene Checkbox „Auch Offline-Inhalte einschließen" (Standard: an, damit
  sich das gespeicherte Verhalten bestehender Profile nicht rückwirkend
  ändert). Die yrewrite-„noindex"-SEO-Ausschlussregel eines Artikels gilt
  davon unabhängig weiterhin immer zusätzlich.
- **Warnhinweis bei fehlendem/verwaistem Theme**: sowohl im Profil-Formular
  (wenn kein eigenes Theme gewählt ist und auch kein globales Standard-Theme
  auflösbar ist) als auch auf der Themes-Übersichtsseite (kein Theme
  angelegt, oder die als Standard hinterlegte Theme-ID existiert nicht mehr)
  erscheint jetzt ein sichtbarer Hinweis statt eines stillen Rückfalls auf
  feste Hartcode-Farben.

## [2.2.0-beta2] - 2026-09-14

### Hinzugefügt
- **Aufklappbares Live-Log auf der Indexierungs-Seite**, direkt unter dem
  Statusband. Zeigt pro Lauf eine Zeile je abgeschlossenem Task (Titel +
  Anzahl Abschnitte) bzw. Fehler - sowohl im Browser-gesteuerten als auch im
  Hintergrund-Modus. Zugeklappt per Default (`<details>`, kein zusätzliches
  JS fürs Auf-/Zuklappen), client-seitig auf die letzten 500 Zeilen begrenzt.
- **Zuverlässigkeits-Analyse für die Hintergrund-Indexierung** unter
  Einstellungen → Check & Debug: prüft, ob ein bereits gestarteter
  Hintergrundlauf auch bei längerer Laufzeit durchhalten kann (PHP-SAPI-Typ,
  `set_time_limit()`-Verfügbarkeit, `max_execution_time`) - komplementär zum
  bestehenden Start-Check und Selbstaufruf-Test, die beide nur prüfen, ob ein
  Lauf überhaupt beginnt/den Server erreicht, nicht ob er durchläuft. Weist
  explizit auf PHP-FPMs `request_terminate_timeout` hin, das `set_time_limit()`
  unabhängig aushebeln kann und von PHP aus nicht auslesbar ist - inklusive
  Empfehlung, bei Unsicherheit auf den inkrementellen Modus mit Cronjob
  auszuweichen statt eines einzelnen langen Laufs.

### Behoben
- **`open_basedir`-Warnung im Systemcheck auf eingeschränktem Shared-Hosting.**
  `SystemCheckService::resolveBinary()` prüfte bei fehlgeschlagenem
  PATH-Lookup zusätzlich feste Standardpfade (`/usr/bin/`, `/bin/`, etc.) per
  `is_executable()` - liegt `open_basedir` außerhalb dieser Pfade (typisch bei
  Shared-Hosting, z.B. nur das eigene Webroot erlaubt), wirft PHP dafür eine
  Warnung ("open_basedir restriction in effect"). Wird jetzt vorab geprüft und
  übersprungen, keine Verhaltensänderung sonst.

### Geändert
- **PDF-Auswahlfelder auf der Profil-Seite werden ausgeblendet, wenn PDF-Text-
  extraktion auf dem Server ohnehin nicht verfügbar ist** (weder `pdftotext`
  noch die PHP-Bibliothek `smalot/pdfparser` gefunden, siehe Einstellungen →
  Check & Debug) - statt PDFs auswählen zu lassen, die beim Indexieren dann
  still ohne Text landen. Zeigt stattdessen einen Hinweis mit Link zum
  Systemcheck.

## [2.2.0-beta1] - 2026-09-11

### Hinzugefügt
- **Hybrid-Suche (Reciprocal Rank Fusion).** Neue optionale Retrieval-Strategie
  `HybridRrfRetrieval`, die MariaDBs natives Volltext-Ranking
  (`MATCH() AGAINST()`, neuer `FULLTEXT INDEX` auf `title`/`content`) mit dem
  bestehenden Vektor-Ranking (`VEC_DISTANCE_COSINE()`) fusioniert (`1/(k+rank)`-
  Formel), statt nur eines der beiden zu nutzen - Treffer, die inhaltlich stark,
  aber embedding-technisch nur mittelmäßig ähnlich sind (z.B. bei exakten
  Eigennamen/Fachbegriffen), bekommen so eine faire Chance. Ersetzt bei
  Aktivierung die bisherige PHP-Re-Ranking-Heuristik (kein doppeltes Sortieren).
  Neuer Schalter „Hybrid-Suche" unter Einstellungen → Chunking & Cache. Nur
  wirksam mit nativem MariaDB-Vektor-Retrieval (ab 11.7/11.8) - sonst
  automatischer Rückfall auf die bisherige Vektorsuche + Re-Ranking-Heuristik,
  kein Bedarf für einen PHP-Fallback-Nachbau. **Bestehende Installationen
  behalten nach dem Update ihr bisheriges Verhalten** (Opt-in), neue
  Installationen starten direkt mit aktivierter Hybrid-Suche.
- **Systemprompt-Transparenz.** Auf der Profil-Seite (Bearbeiten-Ansicht) zeigt
  ein neues, zugeklapptes Panel "System-Prompt anzeigen (Debug)" den
  kompletten, für den aktuell konfigurierten KI-Provider TATSÄCHLICH
  zusammengesetzten System-Prompt des gespeicherten Profils - inklusive der
  fest im Code verankerten Zusatzregeln (Markdown-Formatierung, Themen-
  Trennung, etc.), die bisher nirgends im Backend einsehbar waren. Provider-
  genau: berücksichtigt die jeweils tatsächlich abweichende Payload-Struktur
  von Gemini/Cloudflare/OpenAI-kompatibel/ai_platform statt nur einer
  repräsentativen Version.

### Geändert
- **`ai_platform` ist jetzt der empfohlene Provider, die drei direkten Provider
  gelten als veraltet.** Google Gemini, Cloudflare Workers AI und OpenAI-
  kompatibel bleiben vollständig funktionsfähig (kein Breaking Change, keine
  neue Pflichtabhängigkeit in `package.yml`) - sind aber im Provider-Select
  (Einstellungen → Provider & Parameter) und in der "Einfach"-Übersicht klar
  als veraltet gekennzeichnet, `ai_platform` steht bei Verfügbarkeit an erster
  Stelle. README und Sidebar-Tipps entsprechend aktualisiert.

### Behoben
- **Fehlender Zeit-Kontext bei Gemini/Cloudflare/OpenAI-kompatibel.** Der
  System-Prompt-Aufbau dieser drei Provider baute den Satz "Wichtiger
  Zeit-Kontext: ..." (aktuelles Datum/Uhrzeit), überschrieb ihn aber sofort
  wieder durch den Custom-/Default-Prompt (`=` statt `.=`) - die KI bekam das
  aktuelle Datum bei diesen drei Providern nie tatsächlich mitgeteilt, obwohl
  der Code das vorsah. Nur `ai_platform` (über `PromptBuilder`) war korrekt.
  Beim Bau der neuen Systemprompt-Transparenz-Ansicht entdeckt und behoben.

### Entfernt
- **Tote `addon_docs`/`github_docs`-Reste aufgeräumt.** Diese `source_type`-Werte
  stammten aus dem inzwischen entfernten Developer-Chat (GitHub-/AddOn-Docs-
  Indexierung) und wurden von nichts mehr erzeugt - die zugehörigen SVG-Icons,
  Label-Einträge und Doku-Beispiele in den Einstellungs-Hinweistexten waren
  seitdem funktionslos. Rein kosmetisch, keine Verhaltensänderung.

## [2.1.1] - 2026-09-11

### Behoben
- **„Einfach"-Übersicht meldete fälschlich fehlende Zugangsdaten** beim Provider
  OpenWebUI/OpenAI-kompatibel, wenn nur ein API-Key ohne Base-URL hinterlegt war
  (z.B. für das offizielle OpenAI - die Base-URL ist dort bewusst leer zu lassen).
  Die Prüfung akzeptiert jetzt API-Key ODER Base-URL statt zwingend Base-URL.

## [2.1.0] - 2026-09-07

### Hinzugefügt
- **`aichatignore`-Klassenkonvention**: ein Element mit `class="aichatignore"`
  (auf beliebigem Tag, beliebig tief verschachtelt) wird bei der Indexierung
  vollständig entfernt - praktisch für wiederkehrende Boilerplate ohne
  passendes semantisches `<nav>`/`<footer>`-Tag (z.B. ein Offcanvas-Menü),
  ohne dafür einen CSS-Selektor konfigurieren zu müssen. Einfach die Klasse im
  eigenen Website-Template setzen.

### Geändert
- **Mindestanforderung auf PHP ≥ 8.4 angehoben.** `IndexerService` nutzt jetzt
  durchgängig die spec-konforme `Dom\HTMLDocument`/`Dom\XPath`-API aus PHP 8.4
  statt der alten libxml-basierten `DOMDocument` - u.a. Grundlage für die neue
  `aichatignore`-Konvention (verlässliche, tief verschachtelte
  class-basierte Elementsuche/-entfernung, mit reiner Regex nicht robust
  balancierbar). Nebeneffekt: der bisherige `<?xml encoding="utf-8" ?>`-Hack
  für UTF-8 entfällt (der `overrideEncoding`-Parameter der neuen API
  übernimmt das direkt), und HTML5-Parsing ist jetzt spec-konform statt der
  alten, lockeren libxml-HTML4-Heuristik.

## [2.0.0] - 2026-09-06

### Dokumentation
- **Prompt-Tipps im README**: dokumentiert, dass jeder System-Prompt bereits
  automatisch das aktuelle Datum/die Uhrzeit erhält (`PromptBuilder`/
  `SystemToolService`), inklusive eines Prompt-Snippets, um abgelaufene,
  datumsgebundene Inhalte (Sonderöffnungszeiten, Veranstaltungshinweise)
  aus Antworten herauszuhalten, sowie allgemeiner Hinweise zum Prompt-Schreiben
  (nur aus dem Kontext antworten, Ton/Persona, chat-gerechte Antwortlänge,
  globaler vs. profilspezifischer Prompt).

### Hinzugefügt
- **`uninstall.php`**: Deinstallieren entfernt jetzt vollständig alle
  Addon-Tabellen (`ai_chat_index`, `ai_chat_cache`, `ai_chat_triggers`,
  `ai_chat_retrieval_log`, `ai_chat_profile`, `ai_chat_theme`, `ai_chat_stats`,
  `ai_chat_ratelimit`) statt sie stillschweigend zurückzulassen (bisheriges
  Verhalten ohne `uninstall.php`) - bewusste Entscheidung, auch auf Kosten
  eines unwiderruflichen Verlusts der Profil-/Trigger-/Theme-Konfiguration bei
  einer Deinstallation. `rex_config` wird bereits vom REDAXO-Core automatisch
  geleert, unabhängig davon.

### Behoben
- **Installation schlug mit "Unknown column 'suggest_followup_questions'" fehl,
  wenn eine ältere `ai_chat`-Version zuvor deinstalliert (nicht: die Tabellen
  per DROP TABLE entfernt) und danach neu installiert wurde.** Die
  Backfill-Migration in `install.php` prüfte vor ihren UPDATE-Anweisungen nur,
  ob die Profil-Tabelle überhaupt existiert, nicht ob die jeweilige Spalte
  bereits existiert - eine Alt-Tabelle von vor Einführung von
  `suggest_followup_questions`/`show_sources`/`addressing_mode`/
  `personalization_mode`/`chat_enabled`/`search_enabled` ließ das UPDATE ins
  Leere laufen. Jede UPDATE-Anweisung jetzt einzeln per `hasColumn()`
  abgesichert (Muster wie bereits bei der `extra_source`-Migration) - fehlt
  eine Spalte komplett, übernimmt stattdessen der direkt im Anschluss
  laufende `ensureColumn()`-Aufruf mit seinem Default die Befüllung alle
  bestehenden Zeilen.
- **Antworten konnten normale Aufzählungen (z.B. "Beispiele für Leistungen")
  als rohen HTML-Codeblock statt als lesbare Markdown-Liste ausgeben** -
  sichtbar als grauer "HTML"-Codeblock mit Copy-Button im Chat-Fenster. Die
  gemeinsame Markdown-Formatierungsregel (`PromptBuilder::
  markdownFormattingInstruction()`) wies das Modell an, "auch kurze
  Code-Beispiele" immer in einen Codeblock mit Sprachangabe zu packen - zu
  weit gefasst, das Modell wandte das teils auch auf gewöhnliche Inhalte an.
  Klargestellt: Codeblöcke nur für echten, kopierbaren Code; normale Listen/
  Beispiele/Angebote immer als Markdown-Liste im Fließtext.
- **Antworten konnten Themen aus unterschiedlichen, im Kontext gleichzeitig
  enthaltenen Seiten vermischen** (z.B. Stellenangebote/Praktika in eine
  Antwort zu Leistungen einweben), wenn beide Themen zufällig in denselben
  RAG-Kandidaten landeten. Neue Systemprompt-Regel in allen vier
  Provider-Implementierungen: nur die tatsächlich zur Frage passenden
  Kontext-Abschnitte verwenden, alle anderen vollständig ignorieren.

## [2.0.0-beta3] - 2026-09-06

### Geändert
- **Listen-Seiten Trigger &amp; Antworten, Profile und Themes hatten keine
  Panel-Überschrift** über der Tabelle, anders als YForm-Mappings,
  Cache-Fragen, Retrieval-Log und REDAXOs eigene Modul-Liste
  (`modules/modules`). Jetzt einheitlich mit Titel ("Trigger &amp;
  Antworten"/"Profile"/"Themes").

### Behoben
- **Interne Metadaten-Zeilen (z.B. "Kontext-Hinweis: ...") konnten als
  scheinbar eigener Hinweis/Fußnote in der sichtbaren Antwort auftauchen.**
  `IndexerService::prepareEmbeddingText()` stellt jedem indexierten Abschnitt
  Zeilen wie "Kategorie: ...", "Kontext-Hinweis: ...", "Zusätzliche Keywords:
  ..." oder "Wichtige Fakten: ..." voran, rein zur Einordnung - landet aber im
  selben `content`-Feld, das unveraendert als RAG-Kontext an das Modell geht.
  Ohne expliziten Hinweis konnte das Modell z.B. den Inhalt von
  `embedding_context_hint` als eigene, paraphrasierte Anmerkung unter der
  Antwort ausgeben (siehe Nutzer-Report: "Hinweis: Referenzen sind in der
  Übersicht auf der Startseite verfügbar, ..." - das war nie Website-Inhalt,
  sondern reine Redaktions-Anweisung an die KI). Neue, explizite
  Systemprompt-Regel in allen vier Provider-Implementierungen
  (`PromptBuilder`/Gemini/Cloudflare/OpenAI-kompatibel): solche
  Metadaten-Zeilen sind ausschließlich zur eigenen Einordnung da und dürfen
  niemals - auch nicht paraphrasiert - gegenüber dem Nutzer erwähnt werden.
  Zusätzlich ein regelbasiertes Sicherheitsnetz gegen den woertlichen
  Zitat-Fall von "Kontext-Hinweis: ..." (deckt naturgemäß keine Paraphrasen
  ab - dafür ist die Systemprompt-Regel zuständig).
- **Cache-Fragen/Retrieval-Log zeigten immer "0 Einträge", egal wie viele es
  wirklich gab.** `rex_sql::getValue()` erwartet einen Spaltennamen aus einem
  bereits ausgeführten Query, kein rohes SQL-Statement - `$sql->getValue('SELECT
  COUNT(*) FROM ...')` lieferte deshalb still `null`/`0` zurück, unabhängig von
  der tatsächlichen Zeilenzahl. Erst mit `setQuery()` ausführen, dann per
  Spalten-Alias auslesen.
- **Antworten aus dem FAQ-Vorcache konnten das interne "[Bereich: ...]"-Label
  dauerhaft im Cache-Eintrag behalten**, obwohl Besucher es dank der
  bestehenden Bereinigung nie zu sehen bekamen: `cacheAnswer()` schrieb die
  Antwort, BEVOR `removeLeakedContextLabel()`/`removeUnwantedGreetingPrefix()`
  liefen - sichtbar u.a. in der Cache-Fragen-Übersicht. Bereinigung läuft jetzt
  auch vor dem Cache-Schreiben.
- **Selects auf Retrieval-Log, Cache-Fragen, Statistik, YForm-Mapping,
  Indexierungs-Übersicht und Profile-Struktur-Bereichen** rendern als native,
  unstilisierte Browser-Dropdowns statt im REDAXO-Standard-Look - fehlender
  `rex-select-style`-Wrapper (siehe core/lib/select.php) um `<select
  class="form-control">`. Ergänzt; für die beiden reinen Toolbar-Filter
  (Statistik-Profil/-Zeitraum, Cache-/Retrieval-Log-Profilfilter) stattdessen
  `selectpicker` (Bootstrap-Select, seit je in REDAXOs eigenem Backend
  gebündelt) verwendet, weil `rex-select-style` von einer block-breiten
  Formularzeile ausgeht und in einer kompakten, rechtsbündigen Toolbar-Zeile
  keine sinnvolle Breite fand. "Filtern"/"Zurücksetzen" außerdem zu einer
  `btn-group` zusammengefasst (Muster aus dem `statistics`-Addon) statt zwei
  lose stehender Buttons.
- **YForm-Mapping-Formular: "Sprachen (clang-IDs)" war ein viel zu breites
  Freitextfeld für numerische IDs zum Auswendiglernen.** Jetzt ein Mehrfach-
  Select mit den echten, im System hinterlegten Sprachen (Name + ID sichtbar)
  statt eines Kommalisten-Textfelds - Hilfetext weist darauf hin, dass dies nur
  passt, wenn die gewählte Sprach-Spalte tatsächlich REDAXO-Sprach-IDs
  speichert (der YForm-Regelfall, aber nicht zwingend). Formular zusätzlich in
  klar benannte Abschnitte gegliedert (Basis/Datenquelle/Status &amp;
  Zeitstempel/Sprache/URL/Zusätzliche Felder/Bedingungen) statt einer langen,
  unstrukturierten Feldfolge.
- **Cache-Fragen und Retrieval-Log folgten strukturell nicht demselben Aufbau
  wie die anderen Listen-Seiten (z.B. YForm-Mappings) bzw. REDAXOs eigener
  Modul-Liste (`modules/modules`).** Statuszeile/Filter/Zusatzaktionen standen
  bisher INNERHALB des Panels mit der Listen-Überschrift - jetzt wie im
  Kern-Muster üblich außerhalb, das Panel umschließt ausschließlich die
  Tabelle selbst. Statuszeile jetzt per `rex_view::info()`
  (REDAXO-Standard-Hinweisbox) statt einer eigenen `alert-info`-Box;
  Filterformular ohne manuelles Flex-CSS, nur noch Bootstrap `form-inline`.
  Auf Retrieval-Log stand "Log leeren" bisher als eigene Zeile unterhalb des
  Filters - steht jetzt in derselben Zeile wie "Filtern"/"Zurücksetzen". Auf
  der Statistik-Seite stand "Statistik zurücksetzen" durch
  `justify-content: space-between` am gegenüberliegenden Rand der Toolbar,
  optisch getrennt von Profil-/Zeitraum-Filter - jetzt eine gemeinsame
  Gruppe.

### Behoben
- **Native, unstyled `<select>`-Dropdowns auf mehreren Seiten.** Retrieval-Log,
  Cache-Fragen und sämtliche Felder der YForm-Mapping-Seite (inkl. der
  Zusätzliche-Felder-/Bedingungen-Repeater) rendern ihre `<select
  class="form-control">`-Elemente bisher ohne REDAXOs eigenen
  `rex-select-style`-Wrapper (`<div class="rex-select-style">…</div>`), der
  erst den flachen, eckigen Look mit dem kleinen Pfeil erzeugt (siehe
  core/lib/select.php bzw. jedes über `rex_form` erzeugte Select) - ohne den
  Wrapper zeigte der Browser stattdessen das native, abgerundete
  Betriebssystem-Dropdown. Alle betroffenen Selects entsprechend eingepackt.
  Zusätzlich "Filtern"/"Zurücksetzen" auf Retrieval-Log und Cache-Fragen zu
  einer `btn-group` zusammengefasst (gleiches Muster wie z.B. im
  `statistics`-Addon), statt zwei lose nebeneinanderstehender Buttons.

### Hinzugefügt
- **Optionales Retrieval-Debug-Log.** Bisher protokollierte
  `recordUsageStat()` nur grobe Nutzungsstatistik (Modus/Scope/Status/
  Trefferzahl) - bei einer ausbleibenden oder unpassenden Antwort ließ sich
  nicht nachvollziehen, welche Chunks mit welcher Ähnlichkeit tatsächlich in
  den Kontext gewandert sind. Neue Tabelle `ai_chat_retrieval_log` hält das
  jetzt pro Chat-Anfrage fest (Query, Profil, Scope, ausgewählte Chunks samt
  Similarity/Quelle, ob Re-Ranking aktiv war, ob der Kontext als ausreichend
  galt) - einsehbar unter Index → Retrieval-Log, mit Detailansicht pro
  Anfrage. Standardmäßig deaktiviert (Toggle unter Einstellungen → Check &
  Debug → Debugging), da es laufend zusätzliche Zeilen erzeugt - alte
  Einträge werden automatisch nach 7 Tagen bereinigt. Die Menüseite blendet
  sich selbst aus, solange das Log deaktiviert ist (sonst nur eine dauerhaft
  leere Auswertung), und die Indexierungs-Übersicht zeigt umgekehrt einen
  auffälligen gelben Hinweis in der Sidebar, solange es AKTIV ist - reines
  Debugging soll nicht unbemerkt weiterlaufen. Zusätzlich ein pulsierender
  Punkt direkt am "AI Chat"-Eintrag im Backend-Hauptmenü (AddOns-Liste), nach
  demselben Grundmuster wie Upkeeps eigene Statusindikatoren (eigener
  Buchstabe im Menü) - fällt so auch auf, wenn man sich gar nicht auf einer
  AI-Chat-Unterseite befindet. Bewusst in der Auge-Kernfarbe aus dem
  Indexierungs-Kopfbereich statt neutral/grau, damit es tatsächlich auffällt.
- **Eigenes Icon für das Addon.** Ersetzt das generische REDAXO-Default-Icon
  (Lesezeichen) im Hauptmenü durch eine Sprechblase mit Lupe (steht für Chat
  UND Suche) - gleiches Einbinde-Muster wie bei CKEditor 5 (`package.yml`s
  `page.icon` verweist auf eine eigene CSS-Klasse mit Bild-Hintergrund statt
  eines Font-Awesome-Namens). Der Wert muss zusätzlich die Klasse `rex-icon`
  enthalten, sonst greift REDAXOs eigene Positionierungsregel für Menü-Icons
  nicht und das Icon sitzt versetzt zu allen anderen Einträgen. Größe bewusst
  über dem Standard-Raster, damit es auffällt.
- **Einstellungen → "Systemcheck" umbenannt in "Check & Debug".** Der
  Retrieval-Debug-Log-Schalter (siehe oben) gehört inhaltlich nicht zu
  "Chunking & Cache" (das sind Qualitäts-/Verhaltens-Hebel, keine Diagnose)
  und zieht deshalb auf die Systemcheck-Seite um - der neue Name spiegelt
  wider, dass dort jetzt sowohl Diagnose (Server-Voraussetzungen,
  Hintergrund-Selbstaufruf-Test) als auch Debugging-Schalter zusammen
  stehen.

### Behoben
- **"[Bereich: ...]"-Label tauchte manchmal mehrfach in der sichtbaren
  Antwort auf.** Die bisherige Absicherung (`removeLeakedContextLabel()`)
  entfernte das interne Einordnungs-Label nur genau einmal am Anfang der
  GESAMTEN Antwort - deckte aber nicht den Fall ab, in dem das Modell das
  Label vor JEDEM einzelnen Absatz wiederholt (z.B. "[Bereich: Praktika] …"
  gefolgt von einem zweiten Absatz "[Bereich: Kontakt] …"), obwohl genau
  dieser Fall im Code-Kommentar der Funktion selbst schon beschrieben war.
  Entfernt das Label jetzt am Anfang jedes Absatzes/jeder Zeile, beliebig oft.
- **Live-Suchen ohne Treffer tauchten oft gar nicht in der Statistik auf.**
  Die Entprellung gegen Tastendruck-für-Tastendruck-Zwischenanfragen ("S",
  "Sl", "Slo", …) verwarf bisher jede Anfrage, die ein Präfix-Fortsatz der
  vorherigen war - genau das trifft aber fast immer auch auf die fertig
  getippte, tatsächlich interessante Anfrage zu, die dadurch ebenfalls
  verworfen wurde. Aktualisiert jetzt stattdessen die zuletzt geloggte Zeile
  in-place statt sie zu verwerfen - am Ende einer Tipp-Sequenz steht
  garantiert die tatsächlich finale Anfrage in der Statistik, nicht gar
  keine.

### Geändert
- **Fortschritts-Kärtchen beim Indexieren: Ringe jetzt auf das Augen-Motiv
  abgestimmt.** Ein erster Anlauf hatte die beiden sich drehenden Ringe durch
  einen sich füllenden Fortschritts-Ring ersetzt (echter Prozentwert statt
  Deko) - im direkten Vergleich wirkte die ursprüngliche Dreh-Mechanik aber
  lebendiger. Dabei geblieben: beide Ringe drehen weiter wie zuvor, jetzt
  aber im selben Auge-Motiv wie im Kopfbereich zentriert und farblich darauf
  abgestimmt (gedämpftes Teal außen, warmes Orange innen statt der alten
  Grau-/Blautöne). Das "Atmen" des Augenkerns bleibt als eigene, unabhängige
  Animation erhalten. Ring-/Augenfarbe wechseln automatisch mit dem Status
  (laufend/fertig/Warnung/Fehler), ohne eigene JS-Logik - beides nutzt
  dieselbe Zustandsklasse, die ohnehin schon für den Kartenrahmen gesetzt
  wird.
- **Indexierungs-Seite: Kopfbereich neu gestaltet.** Zwei Anläufe verworfen
  (Aurora-Farbflächen ohne Bezug zur Indexierung, danach ein "Digital
  Rain"-Streifenmuster, das nicht überzeugte) - jetzt fliegen kleine
  Datenpartikel von verschiedenen Seiten auf ein rundes, "beobachtendes"
  Icon zu und verblassen dort, in an REDAXOs eigenes Markenteal angelehnten
  Farben statt eines generischen Blau/Grün. Zwei zurückhaltende, rein
  textuelle Anspielungen für alle, die sie erkennen (ein Tooltip beim
  Hovern über das Icon, ein Kommentar im Quelltext) - keine Zitate, Logos
  oder Standbilder, nur eigene Umformulierungen. Außerdem drehte sich beim
  Hintergrund-Indexlauf ein Cloud-Icon in der Statusanzeige (wirkte seltsam)
  - jetzt ein Zahnrad, wie es für "läuft im Hintergrund" erwartbar ist.
- **Indexierungs-Übersicht aufgeräumt.** Die evergreen-Hinweise
  (Provider-Wechsel, Chunking-Einblick, RAG-Kandidatenfenster-Warnung)
  standen bisher als volle-Breite-Alert-Balken direkt im Hauptfluss und
  konkurrierten optisch mit Status/Fortschritt/Aktionen, obwohl sie meist
  gar nicht akut handlungsrelevant sind. Stehen jetzt als ruhigere Panels in
  einer neuen Sidebar (gleiches Muster wie bei den Einstellungsseiten),
  Hauptspalte zeigt nur noch Status, Fundstellen-Übersicht, laufenden
  Fortschritt und die Aktions-Buttons.
- **Entwickler-Hinweise von der Demo-Seite in die README verschoben.** Die
  Demo zeigte zwei Infoboxen mit Hinweisen zur getrennten Nutzung von
  `<ai-chat>`/Suche und dazu, dass Begrüßung/Prompt/Anrede/Theme etc. im
  echten Betrieb aus dem aufgelösten Profil/Theme statt aus den auf der
  Demo-Seite sichtbaren Attributen kommen - gehört inhaltlich in die
  Entwickler-Dokumentation, nicht in eine Seite, die auch Redakteuren als
  Live-Vorschau dient. Der Profil-/Theme-Hinweis steht jetzt bei
  „Manuelle Einbindung inkl. Assets" in der README, direkt bei den
  Web-Component-Attributen, auf die er sich bezieht.

## [2.0.0-beta2] - 2026-09-05

Kleinere Runde: bessere Retrieval-Qualität, ein paar handfeste Bugfixes,
deutlich mehr Doku.

### Neu
- **Re-Ranking**: Kandidaten werden vor der finalen Auswahl zusätzlich nach
  Stichwort-Überdeckung mit der Frage neu sortiert - kein zusätzlicher
  KI-Aufruf, korrigiert aber einige "warum findet er das nicht"-Fälle.
- **Kategorie-Pfad & eigene Metainfo-Felder** fließen jetzt zusätzlich ins
  Embedding ein (echte REDAXO-Kategorie bei Struktur-Inhalten, URL-Struktur
  als Fallback sonst).
- **JSON-LD-Auswertung erweitert** um `BreadcrumbList`, `FAQPage` und
  Öffnungszeiten (zusätzlich zu Person/Organization/ContactPoint/
  LocalBusiness).

### Behoben
- yrewrites "noindex" wurde beim Indexieren komplett ignoriert - wirkt jetzt.
- Ein interner "[Bereich: ...]"-Hinweis für die KI landete manchmal sichtbar
  in der Antwort.
- Die Indexierungs-Übersicht zeigte für YForm/Medienpool einen falschen
  globalen Status statt der tatsächlichen Profil-Nutzung.

### Sonstiges
- README deutlich ausgebaut: Best Practices, FAQ, ein eigener
  Datenschutz-Abschnitt und zwei Ablauf-Diagramme (bewusst als ASCII, damit
  sie auch in der REDAXO-Hilfe lesbar sind, nicht nur auf GitHub). Reste von
  Hauptprofil/Developer-Chat aus den Texten entfernt.

## [2.0.0-beta1] - 2026-09-04

Der große Umbau: reine, eigenständige Profile statt eines globalen
Hauptprofils, kein Developer-Chat mehr. Breaking Changes, siehe unten -
wer eine der entfernten Sachen konkret braucht, kann sie sich über die
bestehenden Erweiterungspunkte selbst nachbauen.

### Entfernt
- **Hauptprofil.** Kein globaler Fallback mehr für Chat/Suche-Verhalten -
  jedes Profil ist jetzt komplett eigenständig konfiguriert. Bestehende
  Installationen übernehmen beim Update automatisch die zuletzt wirksamen
  globalen Werte in jedes Profil, damit sich erstmal nichts ändert.
- **Globaler Wissens-Pool.** Jedes Profil wählt seine Quellen jetzt selbst
  (Sitemap, Struktur, YForm, PDFs - beliebig kombinierbar, Struktur-Bereiche
  können jetzt auch mehrfach benannt werden). Wissen gezielt zwischen zwei
  Profilen teilen geht über das neue Feld "Wissen teilen mit Profil(en)".
- **Developer-Chat.** Backend-Auto-Chat, REDAXO-Systemwerkzeuge und die
  GitHub-/AddOn-Docs-Indexierung sind komplett raus. Eigene Wissensquellen
  gibt's weiterhin über den `AI_CHAT_CONTENT_PROVIDERS`-Erweiterungspunkt.

### Neu
- Zentrale Theme-Verwaltung: mehrere benannte, wiederverwendbare Themes mit
  Live-Vorschau und alpha-fähigem Colorpicker statt Theme-Feldern in jedem
  Profil einzeln. Folgefragen-Chips haben jetzt außerdem eine eigene,
  unabhängig von der Akzentfarbe einstellbare Farbe.
- FAQ-Vorcaching und Trigger & Antworten sind jetzt je Profil konfigurierbar
  bzw. einschränkbar, statt nur global zu gelten.
- YForm-Mappings werden jetzt wie Profile/Themes als übersichtliche Liste
  verwaltet statt als Wand aus aufgeklappten Formularen.
- Neue Navigation: Profile ist jetzt die Startseite, Trigger/Cache/YForm
  sind Unterseiten von Indexierung, neue Einfach-Einstellungsseite und
  eigene Suche-Einstellungsseite.
- Globaler IP-Testmodus: eigene IP eintragen und die komplette Seite (auch
  eingeschränkte Profile) nur für dich sehen, ganz ohne Login.
- Chunking-Einblick auf der Indexierungs-Übersicht mit konkreter
  Größenempfehlung bei auffälliger Fragmentierung.
- Ladeanzeige für die KI-Zusammenstellung in der Suche.
- Live-Suche filtert jetzt Frage-/Füllwörter (wer/was/macht/tut/...) aus den
  Suchbegriffen raus - weniger thematisch zufällige Treffer.

### Behoben
- Chat-Antworten hängten teils themenfremde Quellen-Links an, sobald die Frage
  den eigenen Domain-/Firmennamen enthielt (z.B. "wann kann ich die KLXM
  erreichen" zog neben dem Kontakt-Link auch zwei unabhängige Blogartikel an,
  einfach weil "klxm" in jeder einzelnen URL steckt). Die Quellen-Relevanzprüfung
  zählt den Domainnamen jetzt nicht mehr mit, der URL-Pfad bleibt aber weiterhin
  ein Signal.
- Boilerplate-Widgets ("Ähnliche Beiträge"/"Links:") landeten im Suchindex
  und wurden von der KI wörtlich nachgeplappert.
- Suchergebnis-Snippets markierten den Domainnamen doppelt in der
  angezeigten URL.
- Schmale Mehrfachauswahl-Felder im Profil-Formular.
- Theme-Live-Vorschau lud das Widget-Skript nicht zuverlässig.
- "Profil testen" zeigte teils Verlauf/Begrüßung eines anderen Profils.
- Hängende Hintergrund-Indexierung auf manchen Servern, dazu ein
  WAF-bedingtes 403 bei manchen Hosting-/Plesk-Setups.
- Statistik-Filter landete nach dem Absenden auf der falschen Seite.

Kompletter technischer Feinschliff wie gewohnt im Git-Log.

## [1.2.0] - 2026-09-03

### Behoben (Indexierung-Seite: doppelte Buttons, komplett überarbeitetes Design)
- Die Buttons "Jetzt indexieren"/"Im Hintergrund indexieren"/"Refresh"/"Abbrechen" standen
  doppelt auf der Seite (einmal in einer "Toolbar" oben, einmal in der Aktions-Box weiter
  unten - zwei parallel gepflegte, nie zusammengeführte Button-Sätze). Die obere Toolbar
  entfällt ersatzlos, inklusive ihrer doppelten JS-Verdrahtung in
  `assets/ai-chat-indexer.js`.
- Neuer, animierter Kopfbereich (Aurora-Farbverlauf + durchlaufender "Scan"-Lichtstrahl,
  passend zum Thema Indexieren/Scannen von Inhalten, reines CSS ohne Bild-/Lottie-Datei -
  gleiche Technik wie der Header des `cke5`-Addons, hier neu umgesetzt).
- Der über 250 Zeilen lange `<style>`-Block direkt im PHP-Output wandert in eine eigene
  Datei (`assets/ai-chat-indexing-backend.css`), analog zu den bereits ausgelagerten
  Settings-Styles.
- Die drei bisher unstyled `<ul>`-Listen (Fundstellen je Quellentyp, aktivierte/verfügbare
  Content-Provider) stehen jetzt als einheitliches Kachel-Raster nebeneinander statt lose
  untereinander gestapelt zu wirken. Der GitHub-Sync-Hinweis nutzt jetzt eine
  theme-/dark-mode-fähige CSS-Klasse statt hartcodierter, nur für helles Theme passender
  Inline-Farben.

### Geändert (Demos & Beispiele auf den aktuellen Stand gebracht)
- Verweis auf die globale Streaming-Einstellung zeigt jetzt auf ihren tatsächlichen,
  aktuellen Ort (Einstellungen → KI-Provider & Parameter, vorher noch der alte Pfad).
- Der Hinweis zum Profil-Feature erwähnt jetzt auch die neuen, ebenfalls je Profil
  einstellbaren Folgefragen/Quellenanzeige sowie die zentrale Theme-Verwaltung (AI Chat →
  Themes) als Quelle für Farben/Avatar/Eckenradius statt pauschal "aus dem Profil".
- CSS-Variablen-Tabelle ergänzt um `--ai-chat-bot-msg-text`/`--ai-chat-user-msg-text`
  (siehe zentrale Theme-Verwaltung weiter oben).

### Geändert (Navigation: Hauptprofil als eigener Reiter, YForm-Tabellen und Systemcheck unter Einstellungen)
- **Hauptprofil** ist jetzt ein eigener Hauptreiter (vorher zwei Unterseiten innerhalb von
  "Einstellungen") mit seinen beiden Seiten "Verhalten & Antworten" und "Erscheinungsbild &
  Suche" - macht deutlicher, dass es sich um profilspezifische Fallback-Werte handelt statt
  um instanzweite Einstellungen.
- **YForm-Tabellen** ist jetzt eine Unterseite von "Einstellungen" statt ein eigener
  Hauptreiter - eine reine Konfigurationsseite (welche YForm-Tabellen indexiert werden),
  kein täglich genutzter Arbeitsbereich wie Profile/Themes/Indexierung.
- **Systemcheck** (Server-/Voraussetzungs-Diagnose: PHP-/REDAXO-Version, PDF-Extraktion,
  Hintergrund-Indexierung, native Vektorsuche, KI-Provider) ist jetzt eine eigene Unterseite
  von "Einstellungen" statt Teil der Statistiken-Seite - eine Diagnose-Frage ("läuft die
  Umgebung korrekt?"), keine Nutzungsauswertung. Die Statistiken-Seite zeigt seitdem
  ausschließlich die Nutzungsstatistik.
- Da "Einstellungen" nach dem Auslagern von Hauptprofil/YForm-Tabellen nur noch echte
  instanzweite Einstellungen enthält, entfällt das bisherige "Global:"-Präfix in den
  Reiter-Titeln (z.B. "Global: Zugriff & Sicherheit" → "Zugriff & Sicherheit") - es wäre ab
  jetzt auf jeder einzelnen Unterseite redundant.

### Geändert (Streaming ist global, Folgefragen/Quellenanzeige sind jetzt je Profil einstellbar)
- **"Live-Antworten streamen (SSE)"** stand bisher auf der "Hauptprofil: Verhalten"-Seite,
  obwohl es schon immer ausnahmslos für alle Profile gleichermaßen galt (reine
  Technik-Einstellung der Antwortauslieferung, keine Profil-Override-Möglichkeit) - die
  Platzierung suggerierte fälschlich, nur das Hauptprofil sei betroffen. Jetzt bei
  **Global: KI-Provider & Parameter**, direkt neben Timeout/Temperature/Token-Limit
  derselben Antwortgenerierung. Reine Verschiebung, keine Verhaltensänderung.
- **"Vorgeschlagene Folgefragen anzeigen"** und **"Quellen/Links in Antworten anzeigen"**
  waren bisher rein global, ohne jede Möglichkeit, sie für ein einzelnes Profil abweichend
  zu setzen. Beide sind jetzt zusätzlich als Profil-Feld verfügbar (Box "Verhalten" in
  einem Profil): "Globale Einstellung übernehmen" (Standard, unverändertes Verhalten)
  oder explizit "An"/"Aus" je Profil - z.B. um bei einem reinen FAQ-Profil Folgefragen
  abzuschalten, ohne das für alle anderen Profile mit zu deaktivieren.

### Neu (Zentrale Theme-Verwaltung statt Theme-Editor je Profil)
- Farben/Avatar/Eckenradius für das Chat-Widget wurden bisher in JEDEM Profil einzeln
  gepflegt (identische Felder mehrfach, keine Wiederverwendung, native
  `<input type="color">`-Felder ohne Transparenz). Jetzt gibt es einen neuen Reiter
  **AI Chat → Themes**: mehrere benannte, wiederverwendbare Themes mit Live-Vorschau, die
  Profile nur noch aus einem Dropdown auswählen (`theme_id`, `NULL` = globales
  Standard-Theme verwenden). Die alten profil-eigenen Theme-Felder bleiben in der
  Datenbank erhalten (keine Datenmigration nötig, still gelegt), bestehende Profile ohne
  eigene Farben verwenden ab sofort automatisch das globale Standard-Theme.
- Neuer, alpha-fähiger Colorpicker (`skerbis/pickit_color`) statt des nativen
  Browser-Farbfelds - Farben können jetzt auch teiltransparent gewählt werden (z.B.
  `#007bffcc`), inklusive Hex-Eingabe, Farbfläche/Regler und Voreinstellungen.
- Die Widget-Position (unten rechts/links) bleibt bewusst unabhängig von Themes -
  weiterhin sowohl global als auch je Profil überschreibbar.
- Jedes Theme hat jetzt eigene Textfarben für Bot- und Nutzer-Sprechblase, statt die
  Bot-Blase zwangsläufig dieselbe Farbe wie die Kopfzeile tragen zu lassen und die
  Nutzer-Blase fest auf Weiß zu belassen - wichtig z.B. bei einer hellen Akzentfarbe
  (Weiß darauf ist kaum lesbar) oder einem dunklen Theme. Zusätzlich lassen sich jetzt
  auch Hintergrund, Textfarbe und Rahmen des Eingabefelds pro Theme setzen - vorher blieb
  das Eingabefeld unabhängig vom gewählten Theme immer weiß, was bei einem dunklen Theme
  wie ein vergessenes UI-Element wirkte. Das bei einer frischen Installation automatisch
  angelegte "Standard"-Theme bekommt für diese fünf neuen Felder jetzt ebenfalls sinnvolle,
  zum Widget-Standardverhalten passende Werte statt leerer Felder.
- Die Live-Vorschau bettet dafür die echte `<ai-chat>`-Widget-Komponente ein (dieselbe
  Technik wie beim bestehenden "Profil testen"-Fenster), statt sie nachzubauen - die
  Vorschau sieht dadurch exakt wie der echte Chat aus (inkl. Kopfzeile, Sprechblasen mit
  korrektem Eckenradius, Eingabefeld und Senden-Button) und bleibt automatisch korrekt,
  auch wenn sich das Widget-Design künftig ändert. Ein Absenden in der Vorschau ist
  bewusst wirkungslos (keine echten Anfragen, kein zugeordnetes Profil).

### Behoben (Theme-Editor: doppelter Colorpicker, Live-Vorschau ohne Wirkung, leere Felder wurden überschrieben)
- War auf einer Instanz noch ein weiteres Addon aktiv, das dieselbe Colorpicker-
  Bibliothek ebenfalls global lädt (z.B. `uikit_theme_builder`), initialisierte sich pro
  Farbfeld eine zweite, überlappende Picker-Oberfläche - jede geladene Kopie der
  Bibliothek scannt unabhängig nach `[data-colorpicker]`-Feldern. Das Attribut wird jetzt
  erst durch ein eigenes Init-Script gesetzt, nachdem alle automatischen Scans bereits
  gelaufen sind, und die Initialisierung danach gezielt genau einmal ausgelöst.
- Das Vorschau-/Init-Script landete durch eine falsche Reihenfolge nie im ausgegebenen
  HTML (wurde dem Formular hinzugefügt, nachdem dessen HTML bereits gerendert war) -
  weder Live-Vorschau noch Colorpicker liefen dadurch jemals automatisch an.
- Ein per Hex-Eingabe getippter Farbwert (z.B. für einen exakten Transparenzwert) wurde
  von der Bibliothek nur in der eigenen Vorschau übernommen, aber nie in das tatsächlich
  gespeicherte Formularfeld geschrieben (nur Ziehen an Farbfläche/Reglern committete
  sofort) - ein Enter/Verlassen des Hex-Feldes übernimmt den Wert jetzt zuverlässig.
- Ein neu angelegtes Theme, bei dem nur eine Farbe bewusst geändert wurde, bekam für alle
  übrigen, unberührten Farbfelder automatisch dieselbe generische Bibliotheks-Vorgabe
  (Blau) statt sinnvoller, feldspezifischer Startwerte - jedes Farbfeld startet jetzt mit
  seinem eigenen passenden Vorgabewert.

### Geändert (Einstellungs-Reiter neu gruppiert: Global vs. Hauptprofil)
- Die sechs Einstellungs-Reiter waren thematisch uneinheitlich gruppiert - z.B. lag
  "Chunking & Feinsteuerung Embeddings" (gilt für ALLE Quellen/Profile) mitten in der
  quellenspezifischen Indexierungs-Seite. Jeder Reiter heißt jetzt explizit „Global: …"
  oder „Hauptprofil: …", damit sofort klar ist, ob eine Einstellung instanzweit gilt oder
  nur der überschreibbare Standardwert ist, den ein Profil für sich ersetzen kann:
  - **Global: Zugriff & Sicherheit** - wie vorher, zusätzlich Rate-Limit,
    Nachrichtenlängen-Limits, Datenschutz-Whitelist und Spam-Begriffe (kamen vorher aus
    "Verhalten" - sind Abuse-/Kosten-Schutz, keine Chat-Persönlichkeit).
  - **Global: KI-Provider & Parameter** - Provider-Auswahl/Zugangsdaten, zusätzlich
    Timeout/Temperature/Token-Limit und die Statistik-Erfassung (kamen aus "Erweiterte
    KI-Parameter").
  - **Global: Indexierungs-Quellen** - welche Quellen überhaupt indexiert werden, ohne
    die jetzt ausgelagerte Chunking-Box.
  - **Global: Chunking & Retrieval** (neuer Reiter) - Chunking, Embedding-Kontext,
    RAG-Abruf und Antwort-Cache/FAQ-Vorcaching an einem Ort, weil das für jede Quelle und
    jedes Profil gleichermaßen gilt. Ersetzt die bisherige Seite "Erweiterte
    KI-Parameter", die komplett entfällt.
  - **Hauptprofil: Verhalten & Antworten** - nur noch Begrüßung/Prompt/Anrede/
    Personalisierung/Quellen-Anzeige (die eigentliche "Persönlichkeit" des
    Standard-Chats).
  - **Hauptprofil: Erscheinungsbild & Suche** - Darstellung wie vorher, zusätzlich die
    Such-Feineinstellungen (kamen aus "Verhalten").
  Alle Config-Werte bleiben unverändert unter ihrem bisherigen Schlüssel gespeichert -
  reine Neusortierung der Formulare, kein Datenverlust.

### Behoben (Hintergrund-Indexierung blieb an einzelnen Dokumenten sehr lange hängen)
- Embedding-Anfragen (für JEDES indexierte Dokument nötig) liefen über denselben,
  konfigurierbaren Timeout wie die Chat-Antwortgenerierung (Standard 120s, für ein
  langsames lokales Modell dort sinnvoll) - ein einzelnes Dokument, bei dem der
  KI-Provider hängt statt zu antworten (z.B. bei einem instabilen Embedding-Gateway),
  konnte die Hintergrund-Indexierung dadurch bis zu 2× diesen Timeout pro betroffener
  Datei blockieren (Haupt-URL + Fallback-URL), bevor die Aufgabe als fehlgeschlagen galt
  und übersprungen wurde - wirkte wie ein Hänger, der "nicht aufgibt". Embedding-Anfragen
  haben jetzt ihren eigenen, deutlich kürzeren Timeout (30s) unabhängig von der
  Chat-Einstellung, da eine Embedding-Antwort so gut wie immer in wenigen Sekunden kommt.

### Neu (Globaler IP-Testmodus: gesamte Website unkompliziert nur für dich freischalten)
- „Erlaubte IPs" (Einstellungen → Zugriff) war rein kosmetisch: steuerte nur, ob das Widget
  ins Markup injiziert wird, nicht aber, ob der API-Endpunkt selbst direkt aufrufbar war -
  wer die URL kannte, kam auch mit falscher IP an Antworten. Jetzt serverseitig
  durchgesetzt, für Chat UND Suche.
- Zusätzlich hebt eine zugelassene IP jetzt die "Sichtbar für"-Einschränkung einzelner
  Profile auf (Domain-/Sprachfilterung bleibt unangetastet) - damit lässt sich die gesamte
  Website mit einem einzigen globalen Feld in einen Testmodus versetzen, in dem nur du (per
  IP, ganz ohne Login) alle Profile inkl. bewusst auf "nur Redakteure/Admins" beschränkter
  siehst, während alle anderen Besucher komplett ausgesperrt bleiben.
- Das Feld zeigt jetzt direkt die eigene aktuelle IP mit Kopieren-Button und einen Live-
  Status, ob diese IP bereits in der Liste steht - kein externes "Wie lautet meine IP"-Tool
  mehr nötig.

### Behoben (Sitemap-Test: irreführende Fehlermeldung bei HTML statt XML)
- Der "Sitemaps prüfen"-Button auf der Indexierungs-Seite zeigte bei einer falschen URL
  (z.B. die Domain-Startseite statt der eigentlichen sitemap.xml) nur die rohe, wenig
  hilfreiche libxml-Fehlermeldung "String could not be parsed as XML" an. Erkennt diesen
  häufigsten Fall jetzt und gibt stattdessen einen konkreten Hinweis, dass die URL wohl auf
  eine normale HTML-Seite statt auf die Sitemap-Datei zeigt.

### Behoben (Zwei stille Regressions aus der „globale Einstellung übernehmen"-Umstellung)
- Die neue nullable Handhabung von `addressing_mode`/`personalization_mode` je Profil (siehe
  vorheriger Eintrag) hatte zwei Stellen übersehen, die den alten, jetzt falschen
  Leer-String-Vergleich noch verwendeten (`boot.php`, „Profil testen"-Vorschau in
  `pages/profiles.php`) - dadurch griff die globale Fallback-Einstellung dort nicht mehr,
  sondern es wurde stillschweigend der (jetzt mögliche) `null`-Wert direkt weitergereicht.
  Beide korrigiert.
- `mb_convert_encoding(..., 'HTML-ENTITIES', ...)` (seit PHP 8.2 deprecated, erzeugt bei
  jedem HTTP-Crawler-Indexierungslauf eine Deprecation-Meldung) durch dasselbe
  XML-Prolog-Präfix-Muster ersetzt, das an anderer Stelle im Code bereits verwendet wird.

## [1.1.0] - 2026-09-03

### Geändert (Admin-Oberfläche: verständlicheres Wording, klarer wo eine Einstellung wirkt)
- Durchgang über alle Einstellungs-/Profil-Seiten mit Fokus auf zwei Fragen: ist die
  Formulierung auch für Admins ohne KI-Hintergrund verständlich, und ist immer klar, ob eine
  Einstellung global oder nur für ein einzelnes Profil gilt? Ergebnis u.a.:
  - „Eigene YForm-Quellen"/„Eigene PDF-Dokumente" heißen nicht mehr unbedingt „exklusiv" -
    ist dieselbe Tabelle/Kategorie zusätzlich global aktiviert, wird sie doppelt indexiert;
    das steht jetzt im Hinweistext, plus eine Live-Warnung im Profil-Formular bei YForm.
  - „Gemeinsamer Wissens-Pool" verweist jetzt konsistent auf „alles unter Einstellungen →
    Indexierung" statt einer unvollständigen Aufzählung einzelner Quellen.
  - Die globalen Darstellung-Einstellungen erwähnen jetzt, dass ein Profil sie über seine
    eigene „Theme"-Box vollständig überschreiben kann.
  - Global „Indexierungs-Quelle" (Struktur/Sitemap) und die profil-eigene „Eigene Sitemap"
    sind zwei komplett getrennte Mechanismen mit ähnlichem Namen - jetzt an beiden Stellen
    als solche benannt statt stillschweigend nebeneinander zu existieren.
  - YForm-Mappings heißen im UI jetzt „Mapping" statt „Profil" - kollidierte vorher
    begrifflich mit den eigentlichen (Chat-Sichtbarkeits-)Profilen.
  - Fehlende Hinweistexte ergänzt (Backend-Chat-Schalter, Reset-Countdown, Verlauf
    kopieren/downloaden, Trigger-Reichweite), veraltete/irreführende korrigiert (der
    „Scope-Switch"-Schalter steuert den Chat, nicht die „Suche", wie der alte Text
    behauptete), interne Implementierungsdetails aus Admin-Texten entfernt (`TODO.md`,
    `assets/i18n/`-Pfad).
  - `addressing_mode`/`personalization_mode` je Profil waren NOT-NULL-Spalten mit
    erzwungenem Default - „leer = globale Einstellung übernehmen" stand zwar im
    Beschreibungstext der globalen Seite, konnte aber nie eintreten, da jedes Profil
    immer einen eigenen konkreten Wert hatte. Beide Felder sind jetzt echt nullable mit
    einer „Globale Einstellung übernehmen"-Option, die auch den aktuell aktiven globalen
    Wert anzeigt.

### Behoben (Backend-Chat: Scope-Wechsel setzte das Gespräch nicht zurück)
- Nach dem Umschalten des Backend-Chat-Fensters (z.B. von "Developer" auf ein Profil wie
  "Standard") beantwortete die KI weiterhin erkennbar im Kontext/Ton des vorherigen Scopes -
  Ursache: der mitgeschickte Konversationsverlauf enthielt weiterhin die letzten Nachrichten
  UNABHÄNGIG vom gerade gewählten Scope, obwohl Scope/Profil-ID für die nächste Anfrage
  serverseitig längst korrekt gewechselt waren. Ein Scope-Wechsel setzt das sichtbare
  Gespräch jetzt zurück (wie der "Verlauf löschen"-Button) - ein Wechsel ist ein Wechsel zu
  einem anderen Assistenten/Wissens-Scope, kein Fortsetzen desselben Gesprächs.

### Behoben (Doppelte/falsch aussehende Quellen-Links, generische Anfragen ohne echte Treffer)
- Dieselbe Seite konnte als 2-4 fast identisch aussehende "Quellen"-Links hintereinander
  erscheinen - z.B. weil eine Seite sowohl über "Struktur" als auch über "Sitemap"
  indexiert wurde (falls beide Indexierungs-Quellen aktiv sind) und dadurch mit leicht
  unterschiedlicher URL zweimal im Index landet, oder weil eine wortgleiche Seite
  tatsächlich mehrfach existiert (z.B. eine jährlich wiederholte Ankündigung). Links werden
  jetzt zusätzlich per normalisierter URL (ohne Query-String/Fragment/trailing Slash) UND
  per Titel entdoppelt - und dieselbe Titel-Dedupe greift jetzt auch schon bei der
  RAG-Kontext-Auswahl selbst, nicht erst bei der Anzeige: mehrere fast identische Seiten
  belegten vorher oft ALLE Top-Treffer-Plätze und ließen dadurch keinen Platz mehr für
  inhaltlich verschiedene, eigentlich passendere Quellen.
- Bei kurzen, generischen Anfragen mit nur einem aussagekräftigen Wort (z.B. "Referenzen",
  "Team", "Leistungen") konnte die reine Vektorsuche mehrere thematisch zufällige Seiten in
  die Top-Treffer heben, obwohl viele tatsächlich passende Seiten das gesuchte Wort wörtlich
  im URL-Pfad tragen (z.B. "/agentur/referenzen/..."). Ein neuer Stichwort-Fallback prüft
  jetzt zusätzlich Titel/Inhalt/URL auf einen direkten Treffer des Suchworts und darf damit
  gezielt schwache Vektor-Treffer (Ähnlichkeit < 0.6) ersetzen - ein bereits stark
  passender Vektor-Treffer bleibt unangetastet. Live gegen echte KLXM-Referenzseiten
  getestet: "Kannst du mir Referenzen nennen" lieferte vorher dieselbe thematisch falsche
  Seite drei- bis vierfach, jetzt drei tatsächlich unterschiedliche, korrekt beschriebene
  Projekt-Referenzen.

### Behoben (Trigger-Zusatzinhalt: Markdown wurde nicht gerendert, KI widersprach dem Trigger)
- Ein per Trigger angehängter Zusatzinhalt (z. B. eine Öffnungszeiten-Tabelle) landete als
  unformatierter Markdown-Rohtext in der Antwort (Überschriften/Tabellen-Syntax wie `##`
  und `| Tag | Öffnungszeiten |` blieb sichtbar statt zu rendern). Ursache:
  `removeUnwantedGreetingPrefix()` fasste mit `\s{2,}` versehentlich nicht nur doppelte
  Leerzeichen, sondern auch Leerzeilen im GESAMTEN Antworttext zusammen - der Trigger-Inhalt
  verschmolz dadurch mit dem Fließtext zu einem einzigen Absatz, bevor Parsedown ihn sah, und
  konnte weder Überschrift noch Tabelle mehr als eigenen Block erkennen. Betrifft jetzt nur
  noch echten horizontalen Whitespace (Leerzeichen/Tabs), Zeilenumbrüche/Absätze bleiben erhalten.
- Zusätzlich behauptete die KI teils fälschlich, ihr fehle die Information, obwohl direkt im
  Anschluss der exakt passende Trigger-Inhalt angezeigt wurde - die KI wusste beim Formulieren
  ihrer eigenen Antwort schlicht nichts vom gleich folgenden Trigger-Block. Ein Trigger-Treffer
  wird jetzt VOR der Antwortgenerierung geprüft: die KI bekommt einen Prompt-Hinweis, dass
  gleich zusätzlicher Inhalt folgt (ohne dessen Inhalt vorwegzunehmen oder zu wiederholen), und
  ein Trigger-Treffer verhindert außerdem den separaten "dazu liegen mir keine Informationen
  vor"-Fallback, der sonst bei dünnem RAG-Kontext zur eigentlichen KI-Antwort gar nicht erst
  gekommen wäre.

### Behoben (Interner Renderer indexierte Editor-/Bearbeitungsansicht statt echter Frontend-Ausgabe)
- Bei der Indexierungs-Methode „Intern (REDAXO-Renderer)" landete teils sichtbare
  Editor-Oberfläche im Suchindex (z. B. Grid-/Container-Bearbeitungshinweise wie
  „Containereinstellungen", „Abstand oben", Modul-interne Dev-/Zurück-Links) statt
  der tatsächlichen Frontend-Ausgabe. Ursache: die Simulation "Artikel wie im
  Frontend rendern" setzte die REDAXO-Property `is_backend`, tatsächlich prüfen
  `rex::isBackend()`/`isFrontend()` aber die Property `redaxo` - die Simulation war
  dadurch wirkungslos, `rex::isBackend()` blieb während des gesamten internen
  Renderings `true`. Module, die abhängig davon zwischen echter Frontend-Ausgabe
  und einer Editor-Vorschau unterscheiden, lieferten entsprechend ihre
  Editor-Variante, die dann mit indexiert und in Suchergebnissen sichtbar wurde.

### Behoben (Domain-/Sprach-eingeschränkte Profile zeigten Chat/Suche nie oder falsch an)
- Sobald ein Profil im „Anzeigebereich" auf bestimmte Domains eingeschränkt
  wurde, verschwand das Chat-/Such-Widget komplett - auch auf der
  eigentlich passenden Domain. Ursache: die Domain-/Profil-Auflösung lief
  bislang auf oberster `boot.php`-Ebene, zu einem Zeitpunkt, an dem
  yrewrite seine eigene Domain-/Pfad-Zuordnung noch nicht fertig
  aufgebaut hat - `rex_yrewrite::getCurrentDomain()` lieferte dort
  zuverlässig `null`, obwohl dieselbe Anfrage beim tatsächlichen
  Seiten-Rendering korrekt auflöst. Die komplette Profil-Auflösung
  (inkl. `rex_clang::getCurrentId()`) läuft jetzt innerhalb der
  `OUTPUT_FILTER`-Callback, zum richtigen, späten Zeitpunkt - behebt
  daneben auch, dass eine Sprach-Einschränkung das Icon fälschlich auf
  allen Sprachen zeigte (derselbe Ursache: `rex_clang::getCurrentId()`
  wurde ebenfalls zu früh gelesen).

### Geändert (Backend-Chat unabhängig von Profilen, Profile sind reine Frontend-Sache)
- Der Backend-Chat (Developer-Chat) hing bisher indirekt an einem Profil mit
  Kontext „Backend"/„Beides" - fehlte ein solches Profil, blieb der Chat
  trotz aktiviertem globalem Schalter unsichtbar. Er hängt jetzt an gar
  keinem Profil mehr: einzige Kriterien sind der globale Schalter
  „Backend-Chat aktivieren" und die Berechtigung des Nutzers.
- Der Umschalter im Backend-Chat-Fenster bietet jetzt neben „Developer" auch
  jedes aktive Profil einzeln zur Auswahl an - ein Wechsel simuliert live,
  wie der Chat für dieses Profil im Frontend antworten würde, ohne die
  Backend-Seite zu verlassen.
- Profile sind damit ausschließlich ein Frontend-Konzept: das „Kontext"-
  Auswahlfeld (Frontend/Backend/Beides) ist aus dem Profil-Formular
  entfernt, neue Profile gelten immer fürs Frontend. Bereits bestehende
  Profile mit Kontext „Backend" werden dadurch inert (galten für den
  Backend-Chat ohnehin nicht mehr) - beim nächsten Speichern wird der
  Kontext automatisch auf „Frontend" migriert.

### Geändert (YForm-Mapping: URL-Profil als Auswahl statt Freitext)
- „URL-Profil" (der Namespace fürs url-Addon) ist jetzt ein Auswahlfeld mit
  den tatsächlich registrierten URL-Profilen statt eines Freitextfelds -
  verhindert Tippfehler und zeigt nur existierende Profile. Fällt auf ein
  Textfeld zurück, wenn das url-Addon nicht verfügbar ist oder keine
  Profile registriert hat, damit ein bereits gespeicherter Namespace nicht
  einfach verschwindet.

### Geändert (YForm-Mapping: URL-Modus zeigt nur das passende Feld)
- „URL-Feld", „URL-Profil" und „URL-Template" standen bisher immer alle drei
  gleichzeitig nebeneinander, obwohl sich der gewählte „URL-Modus" für genau
  eines davon entscheidet - die anderen beiden hatten dann schlicht keine
  Wirkung, ohne dass das erkennbar war. Zeigt jetzt nur noch das zum
  gewählten Modus passende Feld, sowohl bei bestehenden Mappings als auch
  bei neu hinzugefügten.

### Geändert (Profil-Formular logisch gruppiert)
- Die Abschnitte auf der Profil-Bearbeitungsseite heißen jetzt „Allgemeine
  Einstellungen" → „Sichtbarkeit" (Kontext, Sichtbar für, Anzeigebereich/
  Domain/Sprache, Chat/Suche automatisch einbinden) → „Individuelle
  Einstellungen (Indizierung)" (Wissens-Scope, eigene Quellen) →
  „Verhalten" → „Theme" - in genau der Reihenfolge, in der man ein Profil
  sinnvollerweise durcharbeitet. Vorher hieß der Sichtbarkeits-Block
  „Kontext & Sichtbarkeit", was leicht überlesen wurde.
- Das Feld „Zielgruppe" heißt jetzt „Anzeigebereich (Domain/Sprache)" -
  „Zielgruppe" klang nach Personen/Rollen (das steuert bereits „Sichtbar
  für" darüber), gemeint ist aber, auf welcher Domain/in welcher Sprache
  das Profil erscheint.
- Domain-/Sprach-Auswahl unter „Anzeigebereich" verschwindet nicht mehr
  ersatzlos, wenn nur eine Domain/Sprache konfiguriert ist (vorher: das
  Auswahlfeld wurde komplett weggelassen, obwohl die Optionen „Nur
  bestimmte Domains"/"-Sprachen" weiterhin wählbar blieben) - stattdessen
  erscheint ein Hinweis, warum es dort nichts auszuwählen gibt.

### Neu (Systemcheck, zusammengeführt mit den Statistiken)
- Die Statistik-Seite (jetzt Landing-Page von AI Chat) zeigt oben einen
  Systemcheck: PHP-/REDAXO-Version, PDF-Textextraktion (pdftotext vs.
  smalot/pdfparser-Fallback), Voraussetzungen für die Hintergrund-Indexierung,
  natives Vektor-Retrieval, KI-Provider-Konfiguration - vorher verstreut
  (Vektor-Status nur auf der Indexierung-Seite) oder nur als Fehlermeldung im
  Versuch sichtbar. `SystemCheckService` bündelt das an einer Stelle;
  `resolveBinary()`/`backgroundRunnerDiagnostics()` (vorher privat in
  `Api\ChatIndex`) und `PdfTextExtractor`s eigene Binary-Suche nutzen jetzt
  dieselbe Stelle statt eigener Kopien.
- Die Nutzungsstatistik kennt jetzt Profile: neuer `profile_id`-Spalte an
  `rex_ai_chat_stats`, ein Profil-Filter neben dem Zeitraum-Filter, und eine
  "Anfragen je Profil"-Übersicht. Zeilen von vor diesem Feld (und Anfragen
  ganz ohne aufgelöstes Profil) laufen unter "Kein Profil (global)".

## [1.0.1] - 2026-09-03

### Verbessert (Such-Widget: KI-Antwortbox)
- Eine lange KI-Antwort im Such-Overlay schiebt nicht mehr die eigentliche
  Trefferliste weit nach unten - die Antwortbox begrenzt ihre Höhe jetzt und
  bekommt bei Bedarf einen „Mehr anzeigen"/„Weniger anzeigen"-Umschalter. Ein
  eventueller Quellen-Block („Links:") bleibt dabei immer vollständig
  sichtbar, auch eingeklappt.
- Code-Beispiele (Inline und Blöcke) in der Antwort sehen jetzt unabhängig
  vom Website-Theme konsistent aus - das Such-Overlay läuft anders als
  `<ai-chat>` (Shadow DOM) im Light DOM der Seite und übernahm bisher
  ungewollt globale `<code>`-Styles der jeweiligen Website (z.B. UIkits
  pinkes Standard-Inline-Code), inklusive Abschneiden bei langen einzeiligen
  Code-Schnipseln ohne Zeilenumbruch.

### Behoben (Fataler Fehler im Frontend bei bestimmten yrewrite-Multidomain-Konstellationen)
- `rex_yrewrite::getCurrentDomain()` wirft in manchen Multidomain-/
  Mehrsprachen-Setups (z.B. eine Sprache offline, siehe [#1](https://github.com/FriendsOfREDAXO/ai_chat/issues/1))
  selbst einen fatalen Fehler statt wie dokumentiert `null` zurückzugeben
  (`Call to a member function getId() on null` in yrewrite intern) - legte
  bislang das komplette Frontend lahm, sobald ai_chat aktiv war. Alle vier
  Aufrufstellen laufen jetzt über die neue, defensive
  `YrewriteDomainResolver::getCurrentDomain()` (fängt das ab und liefert
  `null`), inklusive eines zusätzlichen fehlenden Null-Checks bei der
  PDF-URL-Auflösung (`MediaPoolContentProvider`/`IndexerService`).

### Neu (Globale PDF-Indexierung, gleichwertig zur profil-eigenen)
- Die Indexierung-Einstellungen (AI Chat → Indexierung & Chunking) haben jetzt
  dieselben zwei PDF-Auswahlfelder wie ein Profil („PDF-Dokumente" +
  „PDFs aus Medienpool-Kategorien") – global ausgewählte PDFs tragen zum
  gemeinsamen Wissens-Pool bei, exakt nach demselben Muster wie die
  profil-exklusive Auswahl. Kein separates Aktivieren-Häkchen in der
  „Content-Provider aktivieren"-Liste – wie beim Profil ist die Auswahl selbst
  die Aktivierung.
- `MediaPoolContentProvider` ist damit kein rein profil-exklusiver Provider mehr;
  `renderSourceFields()` rendert die beiden Felder für globale Einstellungen UND
  Profile aus derselben Stelle, damit beide nie auseinanderlaufen.

### Geändert (Profile ersetzen die globalen Sichtbarkeits-Schalter vollständig)
- Sobald mindestens ein aktives, frontend-fähiges Profil existiert, sind die globalen
  Schalter „Chat im Frontend anzeigen"/„Suche im Frontend aktivieren" komplett
  wirkungslos und in den Einstellungen entsprechend deaktiviert – jedes Profil
  entscheidet dann eigenständig über die Felder „Chat/Suche automatisch einbinden"
  (Standard dort: aktiv, kein „globale Einstellung entscheidet" mehr). Ohne aktive
  Profile bleiben die globalen Schalter die alleinige Instanz – Profile sind
  weiterhin komplett optional. Vorher konnten globaler Schalter und Profil
  gleichzeitig um dieselbe Entscheidung „konkurrieren", was zu widersprüchlichem
  Verhalten führte (Chat/Suche mal an, mal aus, je nachdem welche Einstellung
  zuletzt geändert wurde).
- `ProfileTheme::resolve*()`/`buildInlineStyle()` akzeptieren jetzt ein nullbares
  Profil und fallen dann direkt auf die globale Darstellung zurück – nötig, damit
  der Fall „keine aktiven Profile" (reiner globaler Fallback) nicht auf einen
  Methodenaufruf mit `null` crasht.

### Neu (PDF-/Dokument-Indexierung aus dem Medienpool)
- Profile können jetzt PDF-Dateien aus dem Medienpool indexieren – einzeln ausgewählte
  Dokumente und/oder ganze Medienpool-Kategorien, exklusiv für das jeweilige Profil (kein
  globaler „alle PDFs indexieren"-Modus). Neue Felder „Eigene PDF-Dokumente" (nativer
  REDAXO-Mehrfach-Datei-Picker) und „PDFs aus Medienpool-Kategorien" auf der Profil-Seite.
- Textextraktion nutzt, falls auf dem Server vorhanden, `pdftotext` (poppler-utils) für
  bessere Qualität bei komplexem Layout, sonst die reine PHP-Bibliothek
  `smalot/pdfparser` (kein Systembinary nötig, läuft auf jedem Hosting). Kein OCR –
  gescannte/reine Bild-PDFs liefern leeren Text und werden übersprungen statt einen
  Fehler auszulösen.
- Extrahierter Text wird vor der Weiterverarbeitung auf gültiges UTF-8 bereinigt –
  manche PDFs (v.a. mit ungewöhnlichen internen Font-/Encoding-Deklarationen) liefern
  sonst Byte-Sequenzen, an denen der anschließende Embedding-Request scheitern würde.
- Die Live-Suche (`search()`) berücksichtigt jetzt auch exklusiv indexierte Quellen
  (PDFs UND YForm-Tabellen) unabhängig davon, ob der jeweilige Content-Provider zusätzlich
  für den globalen Shared Pool aktiviert ist – vorher tauchten profil-exklusive Inhalte im
  Chat/RAG-Pfad zwar auf, waren aber für die Live-Suche unsichtbar.

### Neu (Trefferhervorhebung in der Suche)
- Suchergebnis-Snippets markieren den gefundenen Suchbegriff jetzt optisch
  (`<mark>`-Hervorhebung mit der Akzentfarbe des Widgets). Serverseitig sauber
  HTML-escaped, damit ein Suchbegriff mit `<`/`&`/Anführungszeichen die Darstellung nicht
  durcheinanderbringen oder Markup einschleusen kann.

### Geändert (Inkrementelles Refresh läuft jetzt immer im Hintergrund)
- „Refresh (inkrementell)" lief bisher als einzelner, synchroner Request im Browser-Tab
  (Timeout-Risiko bei größerem Index, Tab musste offen bleiben). Läuft jetzt wie „Im
  Hintergrund indexieren" über den entkoppelten Server-Worker (`Api\ReindexWorker`, jetzt
  mit `mode=incremental`) – Fortschritt kommt live aus `IndexRunStore`, der Tab kann
  geschlossen werden. Braucht dieselbe Server-Voraussetzung (shell_exec + curl/wget) wie
  der Hintergrund-Button und ist entsprechend deaktiviert, wenn die nicht verfügbar ist.

### Behoben (Live-Suche ignorierte den Profil-Scope komplett)
- **`search()` filterte nie nach `profile_id`**: Ein Profil mit „Nicht nutzen" bei
  „Gemeinsamer Wissens-Pool" (isolierter Wissensstand) bekam in der Live-Suche trotzdem
  Treffer aus dem Shared Pool und aus fremden Profilen zu sehen, sobald der Quellentyp
  passte – der Chat/RAG-Pfad (`findSimilarContent()`) hatte diese Profil-Grenze schon
  immer, die Suche kannte sie gar nicht. Jetzt dieselbe Regel: `use_shared_scope=1` sieht
  Shared Pool + eigene Quellen, `use_shared_scope=0` ausschließlich die eigenen.

### Behoben (Profil-Erzwingung von Chat/Suche wurde serverseitig ignoriert)
- **`resolveFrontendAccessDenial()` prüfte nur die globalen Schalter**
  („Chat im Frontend anzeigen"/„Suche im Frontend aktivieren"), nicht das
  Tri-State-Override eines Profils (`chat_enabled`/`search_enabled`). Waren
  beide globalen Schalter aus, blockte dieser Endpoint jede Anfrage mit einer
  leeren, fehlerfreien Antwort – selbst wenn `boot.php` das Widget wegen
  eines Profil-Force-On längst korrekt angezeigt hatte. Prüft jetzt dieselbe
  Tri-State-Logik wie `boot.php`.
- `pages/settings.access.php` warnt jetzt direkt neben den globalen
  Sichtbarkeits-Schaltern, wenn ein oder mehrere aktive Profile Chat/Suche
  per Tri-State erzwingen, samt Link zur Profil-Seite.

### Behoben (Markdown-Formatierung von KI-Antworten ging teilweise verloren)
- Mehrzeilige Code-Beispiele kamen vom Modell gelegentlich als einzelne
  Inline-Backticks statt eines Codeblocks zurück, und Listen direkt nach
  einem Absatz ohne Leerzeile wurden nicht als Liste erkannt (CommonMark/
  Parsedown-Regel) – beides ließ die Antwort als ein einziger,
  unformatierter Absatz erscheinen. System-Prompt aller vier Provider weist
  das Modell jetzt explizit auf saubere Markdown-Formatierung hin
  (`PromptBuilder::markdownFormattingInstruction()`); zusätzlich fügt
  `normalizeAnswerMarkdown()` als Sicherheitsnetz eine Leerzeile vor
  Listenzeilen ein, die direkt auf Fließtext folgen.

## [1.0.0] - 2026-09-02

Kompletter Neuanfang: Das Addon heißt jetzt `ai_chat` (vormals `klxmchat`/„KLXM
Chat & Search"), ist als FriendsOfREDAXO-AddOn aufgesetzt und beginnt seine
Versionierung bei 1.0.0. Keine automatische Migration bestehender
`klxmchat`-Installationen (Daten/Config bleiben unangetastet, `ai_chat` startet
leer) – siehe README für Details.

### Rebrand
- Verzeichnis, PHP-Namespace (`FriendsOfRedaxo\AiChat`), DB-Tabellen
  (`ai_chat_*`), Config-Namespace, Permission (`ai_chat[...]`),
  `rex-api-call`-Endpunktnamen (`ai_chat_query`/`_index`/`_test`/
  `_cloudflare_models`/`_reindex_worker`), Custom-Element-Tags
  (`<ai-chat>`/`<ai-search>`) und Asset-Dateinamen einheitlich umbenannt.
- Tote Legacy-Widget-Dateien entfernt (`klxm-chat.js`, `-v2.js`, `-v3.js`,
  `-bundle.js` – geladen wurde ohnehin nur die vormalige `-v4.js`, jetzt
  `ai-chat.js`).
- Umstellung auf MIT-Lizenz (vormals kommerziell lizenziert).

### Profile statt globaler Konfiguration
- **Mehrere Chat-Profile statt einer globalen Konfiguration**: Jedes Profil
  hat eigenen Kontext (Frontend/Backend/Beides), eigene Sichtbarkeit
  (Besucher/Redakteure/Admins), eigene Zielgruppe (alle/bestimmte
  Domains/bestimmte Sprachen), eigenen Prompt, eigene Begrüßung/Anrede/
  Personalisierung/Reset-Countdown/Verlauf-kopieren-Einstellung sowie eine
  eigene Oberflächen-Sprache (`ui_language`) und optionale KI-Antwortsprache.
  Ein Default-Profil wird bei der Installation automatisch angelegt, sodass
  ein frischer Install ohne weitere Konfiguration sofort einen
  funktionierenden Chat zeigt.
- **Wissens-Scope pro Profil**: Die globale Indexierung bleibt als „Shared
  Pool" bestehen. Ein Profil sieht diesen Pool zusätzlich zu seinen eigenen
  Quellen, wenn „Nutze Shared Scope" aktiviert ist – oder ausschließlich
  seine eigenen, exklusiv zugeordneten Inhalte, wenn nicht. Profile können
  eigene Quellen indexieren: eine Auswahl bestimmter YForm-Mappings, eine
  eigene Sitemap (in benannte Bereiche wie „Allgemein"/„News" gruppierbar),
  oder ein Struktur-Mountpoint.
- **Eigener Prompt pro Profil**, providerübergreifend – wirkt nur im
  Frontend-Zweig; der feste Developer-Systemprompt bleibt unverändert.
- **„Profil testen"**: Jede Profil-Bearbeitungsseite zeigt ein echtes,
  sticky positioniertes `<ai-chat>`-Widget fest gebunden an genau dieses
  Profil – testet den gespeicherten Stand inkl. Prompt, Anrede,
  Wissens-Scope und Theme.
- **Theme je Profil**: Akzentfarbe, weitere Farben, Eckenradius, Position
  und Avatar überschreiben die globale Darstellung nur für dieses Profil –
  leer gelassen gilt die globale Einstellung. Live-Vorschau beim Tippen,
  „Theme zurücksetzen"-Button.
- **Chat/Suche je Profil erzwingbar**, unabhängig von der globalen
  Einstellung für andere Profile.
- **Backend-Seite „Profile"** zum Anlegen/Bearbeiten/Löschen – interaktiv
  (kontext-/zielgruppe-/quelle-abhängige Felder blenden sich automatisch
  ein/aus) mit Info-Panel und Tooltips. Warnt vor Prioritäts-Kollisionen
  zwischen zwei Profilen mit gleicher Priorität.
- `boot.php` löst pro Aufruf EIN Profil auf (`ProfileResolver`) und steuert
  damit Chat UND Suche im Frontend gemeinsam.
- Serverseitige Zugriffskontrolle: Die vom Client mitgeschickte `profile_id`
  wird bei echten Frontend-Anfragen ignoriert und serverseitig neu
  zugeordnet – nur Backend-Nutzer dürfen eines explizit wählen (für „Profil
  testen" und den Backend-Chat).
- Optionaler Sprachfilter je YForm-Mapping (Sprach-Spalte + clang-IDs).

### Suche
- Eigener „Suchen"-Button neben der Live-Suche mit Debounce.
- Trefferliste erscheint sofort; eine optionale KI-Zusammenstellung über
  mehrere Bereiche lädt asynchron nach (eigene Beschriftung „Überblick über
  die Bereiche" und eigene Gestaltung, damit sie nicht mit einer direkten
  Antwort verwechselt wird).
- Benannte Sitemap-Bereiche erscheinen als eigene Facette neben den
  bestehenden Typ-Filtern.
- Das Suchfenster schließt sich nicht mehr versehentlich, wenn eine
  Text-Selektion per Maus-Drag über den Rand des Suchfelds hinausgeht.

### Übersetzbare Widget-Oberfläche
- Chat- und Such-Widget sind übersetzbar (Buttons, Platzhalter,
  Statusmeldungen – nicht die KI-Antwort selbst): JSON-Sprachdateien
  (`assets/i18n/de.json`, `en.json`), PHP-Loader (`WidgetTranslator`, mit
  Extension Point `AI_CHAT_WIDGET_TRANSLATIONS`) sowie ein gemeinsamer,
  minimaler JS-Loader für Chat und Suche (`assets/ai-i18n.js`). Gesteuert
  über das `ui-language`-Feld des Profils. Neue Sprache = neue JSON-Datei,
  kein Code nötig; fehlende Schlüssel fallen auf Deutsch zurück.

### Natives Vektor-Retrieval
- MariaDB `VECTOR`/`VECTOR INDEX` wird automatisch genutzt, wenn verfügbar
  (ab 11.7 Preview/11.8 GA) – deutlich schnellere Ähnlichkeitssuche als die
  PHP-Brute-Force-Berechnung bei großem Index. Capability-detected
  (`VectorCapability`, „Neu prüfen"-Button auf AI Chat → Indexierung), die
  PHP-Berechnung bleibt als Fallback für ältere MariaDB/MySQL-Versionen
  erhalten – beide stehen hinter einem gemeinsamen
  `RetrievalStrategyInterface`. Spalte/Index werden beim vollen Reindex
  automatisch angelegt/aktualisiert, inkl. sauberem Neuaufbau bei
  gewechseltem Embedding-Modell.

### Indexierung
- Chunk-Titel tragen keinen technischen „(N)"-Suffix mehr in
  Suchergebnissen.
- Ausschluss-Selektoren (`index_http_exclude_selectors`) werden jetzt auch
  für Sitemap-URLs ausgewertet, nicht nur für den HTTP-Crawl-Zweig; mehrere
  kommagetrennte Haupt-Selektoren mit mehreren Treffern statt nur des
  ersten Treffers des ersten Selektors.

### KI-Provider
- **Neuer Provider: `ai_platform`-Addon** – nutzt dessen zentrale,
  Symfony-AI-basierte Profilverwaltung (OpenAI/Anthropic/Google/
  Ollama/OpenAI-kompatibel) statt eigener API-Keys; eigene Profile für Text
  und Embedding je Zweck auswählbar. Nur sichtbar, wenn `ai_platform`
  installiert ist. `PromptBuilder` als gemeinsame Stelle für System-/
  User-Prompt-Aufbau eingeführt, damit der neue Provider die bestehende
  Logik von Gemini/OpenAI-kompatibel/Cloudflare nicht dupliziert.
- **Antwortsprache je Profil**: lässt die KI unabhängig von der
  Oberflächen-Sprache in einer festgelegten Sprache antworten,
  providerübergreifend – wirkt auch auf vorgeschlagene Folgefragen.

### Missbrauchsschutz
- Prompt-Injection-/Jailbreak-Erkennung (z.B. „ignoriere alle vorherigen
  Anweisungen") – wirkt für Chat UND Suche.
- Wiederholte Angriffsversuche beenden die Konversation ab dem dritten
  erkannten Versuch freundlich statt sie hart abzublocken.
- Erkannte Angriffe lösen eine temporäre IP-Sperre über das
  `upkeep`-Addon aus, sofern installiert.
- Sinnlose Such-/Chat-Anfragen (leer, nur Sonderzeichen, zu kurz,
  Kauderwelsch) werden erkannt, bevor sie die KI belasten.

### Robustere API-Responses
- Absicherung gegen von PHP-Warnings korrumpierte JSON-/SSE-Antworten
  (`ob_start()` + Buffer-Clean vor jedem Response) in einem gemeinsamen
  `JsonResponseTrait` konsolidiert und auf alle API-Endpunkte angewendet.
- Ein neuer Sende-Vorgang oder ein Reset bricht eine noch laufende (auch
  streamende) Antwort sauber per `AbortController` ab; ein einzelner,
  echter Netzwerkfehler löst automatisch einen einmaligen Retry aus, bevor
  die „Verbindungsproblem"-Meldung erscheint.
- Alle API-Endpunkte geben die PHP-Session sofort frei, damit
  nebeneinanderlaufende, session-gebundene Anfragen sich nicht gegenseitig
  blockieren.

### Erweiterbarkeit
Konsequent auf austauschbare Bausteine übertragen statt hart verdrahtet –
jeweils Interface/Registry + Extension Point:
- `AI_CHAT_CONTENT_PROVIDERS` – eigene Content-Provider registrieren.
- `AI_CHAT_REGISTER_PROVIDERS` – eigene KI-Provider registrieren.
- `AI_CHAT_PROFILE_CANDIDATES` – Profil-Auswahl vor der finalen Entscheidung
  filtern/umsortieren.
- `AI_CHAT_WIDGET_TRANSLATIONS` – zusätzliche Sprachen/Schlüssel für die
  Widget-Oberfläche nachliefern.

## Ältere Historie

Vor `ai_chat` hieß dieses Addon `klxmchat`/„KLXM Chat & Search" und wurde
unter eigenem Namen bei [KLXM/klxmchat](https://github.com/KLXM/klxmchat)
entwickelt. Diese Historie ist im alten Repository weiterhin einsehbar und
wird hier nicht fortgeführt.
