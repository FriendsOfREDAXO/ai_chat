<?php

declare(strict_types=1);

namespace FriendsOfRedaxo\AiChat\Service;

use rex_addon;

/**
 * Baut System-/User-Prompt aus Scope, Personalisierung und RAG-Kontext zusammen -
 * die gleiche Logik, die GeminiService/OpenAiCompatibleService/CloudflareService
 * aktuell jeweils inline in ihrer eigenen buildGenerationPayload()-Methode
 * dupliziert. Neue Provider-Integrationen (z.B. AiPlatformService) nutzen diese
 * gemeinsame Stelle statt eine fünfte Kopie zu erstellen; die drei bestehenden
 * Services bleiben unangetastet (siehe TODO.md fuer die Nachziehen-Empfehlung).
 */
class PromptBuilder
{
    /**
     * @param array<string, mixed>|null $personalization
     */
    public static function buildSystemPrompt(?array $personalization, ?string $systemPromptOverride = null, ?string $addressingModeOverride = null, ?string $answerLanguageOverride = null): string
    {
        $systemPrompt = 'Wichtiger Zeit-Kontext: ' . SystemToolService::getDateTimeContext() . "\n\n";

        $addon = rex_addon::get('ai_chat');
        $customPrompt = $systemPromptOverride ?? (string) $addon->getConfig('frontend_prompt');
        $systemPrompt .= '' !== $customPrompt
            ? $customPrompt
            : 'Du bist ein hilfreicher Assistent für diese Website. Nutze den folgenden Kontext, um die Frage des Nutzers zu beantworten.';

        // Jedes Profil traegt addressingMode als echten, eigenstaendigen Wert (kein globaler
        // Fallback mehr seit der Hauptprofil-Entflechtung) - 'auto' bleibt der Default nur fuer
        // den seltenen Fall, dass gar kein Profil aufgeloest werden konnte.
        $addressingMode = $addressingModeOverride ?? 'auto';
        if ('formal' === $addressingMode) {
            $systemPrompt .= "\n- Sprich den Nutzer durchgehend förmlich mit 'Sie' an.";
        } elseif ('informal' === $addressingMode) {
            $systemPrompt .= "\n- Sprich den Nutzer durchgehend mit 'Du' an.";
        } elseif ('neutral' === $addressingMode) {
            $systemPrompt .= "\n- Verwende eine neutrale Sprache ohne direkte Anrede mit 'Du' oder 'Sie'.";
        } elseif ($personalization) {
            if ('informal' === ($personalization['mode'] ?? 'formal')) {
                $systemPrompt .= "\n- Sprich den Nutzer mit 'Du' an (Duzen).";
                if (!empty($personalization['name'])) {
                    $systemPrompt .= "\n- Der Name des Nutzers ist: " . $personalization['name'];
                }
            } else {
                $systemPrompt .= "\n- Sprich den Nutzer förmlich mit 'Sie' an (Siezen).";
            }
        }

        $systemPrompt .= "\n- Stelle keine Rückfrage zur Anrede (Du/Sie), frage nicht nach dem Namen und frage nicht 'Wer bist du?', außer der Nutzer fragt ausdrücklich danach.";
        $systemPrompt .= "\n- Starte ohne Smalltalk und ohne reine Begrüßungsfloskel, sondern antworte direkt inhaltlich auf die Frage.";
        $systemPrompt .= self::contextRules();

        $additionalContext = (string) $addon->getConfig('frontend_additional_context');
        if ('' !== $additionalContext) {
            $systemPrompt .= "\n\nZusätzliche Informationen:\n" . $additionalContext;
        }

        $systemPrompt .= "\n\n" . self::markdownFormattingInstruction();
        $systemPrompt .= "\n\n" . self::notFoundInstruction() . " " . self::answerLanguageInstruction($answerLanguageOverride);
        $systemPrompt .= self::abuseFlagInstruction();

        return $systemPrompt;
    }

    /**
     * Regeln zum Umgang mit dem RAG-Kontext (Bereichs-Markierungen, Metadaten-Zeilen, kein
     * Verweis auf "Kontext"/"Dokumente", nur passende Themen) - geteilt von allen Providern,
     * damit die Prompts nicht auseinanderlaufen (vorher je Provider eine eigene Kopie).
     */
    public static function contextRules(): string
    {
        return "\n- Ein Kontext-Abschnitt kann mit \"[Bereich: Name]\" markiert sein - das ist der Themenbereich, aus dem der Abschnitt stammt (z.B. \"Allgemein\" vs. \"News\"). Ist ein Bereich zusätzlich mit \"(aktuell)\" gekennzeichnet, enthält er die neuesten/zeitkritischen Inhalte - bevorzuge ihn, wenn der Nutzer nach dem aktuellen/neuesten Stand fragt. Diese Markierung ist nur eine interne Einordnungshilfe für dich - übernimm sie niemals wörtlich in deine Antwort, ebenso wenig Nummerierungen wie \"DOKUMENT 1\"." . "\n- Ein Kontext-Abschnitt kann eigene Metadaten-Zeilen am Anfang enthalten, z.B. \"Kategorie: ...\", \"Kontext-Hinweis: ...\", \"Zusätzliche Keywords: ...\" oder \"Wichtige Fakten: ...\". Das sind interne Einordnungs-/Priorisierungshilfen NUR für dich, keine Inhalte der Website. Erwähne, zitiere oder paraphrasiere diese Zeilen oder ihren Inhalt NIEMALS gegenüber dem Nutzer - auch nicht als eigene Anmerkung, Hinweis oder Fußnote unter deiner Antwort. Deine Antwort darf ausschließlich die eigentliche Nutzerfrage inhaltlich beantworten." . "\n- Der Nutzer sieht den Kontext nicht. Sprich ihm gegenüber deshalb nie von \"Kontext\", \"bereitgestellten Dokumenten\" oder \"vorliegenden Informationen\", sondern antworte so, als kenntest du die Inhalte der Website." . "\n- Abschnitte mit \"Stand: TT.MM.JJJJ\" sind datierte Meldungen. Was dort steht, galt zu diesem Datum – stelle ältere Meldungen (z. B. vorübergehende Schließungen, Termine) nie als aktuellen Zustand dar; dauerhafte Angaben von Seiten ohne Datum haben Vorrang. Beziehe bei Fragen nach \"jetzt\", \"heute\" oder \"morgen\" den Zeit-Kontext oben ein (Wochentag, Uhrzeit).\n- Der Kontext kann Abschnitte zu mehreren, unterschiedlichen Themen enthalten (z.B. Leistungen/Angebote, Referenzen, Stellenangebote/Praktika, News). Nutze für deine Antwort ausschließlich die Abschnitte, die zur tatsächlich gestellten Frage passen, und ignoriere alle anderen vollständig. Vermische niemals unterschiedliche Themen in einer Antwort, nur weil beide im Kontext vorkamen - z.B. gehören Praktikums-/Stellenangebote nicht in eine Antwort zu Leistungen, außer der Nutzer fragt ausdrücklich danach."
            . "\n- Gilt ein Abschnitt nur für einen bestimmten Bereich (z. B. eine Region, einen Kreis, eine Liga, Altersklasse oder Abteilung), sag das in der Antwort dazu und übertrage die Regel nicht auf andere Bereiche."
            . "\n- Vergleiche Termine mit dem heutigen Datum aus dem Zeit-Kontext: Was davor liegt, ist vorbei und wird nie als bevorstehend genannt. Termine mit dem Zusatz „(vorbei)“ sind bereits vergangen – nenne sie nie als nächste oder kommende Termine. Gibt es keine späteren Termine im Kontext, sag das und verweise auf die passende Seite."
            . "\n- Nenne eine Ansprechperson nur, wenn sie laut Kontext für genau das gefragte Thema zuständig ist. Passt keine, nenne keine."
            . "\n- Besteht die Nachricht nur aus einem Stichwort oder Namen, fasse kurz zusammen, was die Website dazu bietet. Passt nichts im Kontext dazu, frage kurz nach, was genau gesucht wird."
            . "\n- Schreibe keine Web-Adressen, die nicht wörtlich im Kontext stehen; passende Seiten werden unter der Antwort verlinkt.";
    }

    /**
     * Verhalten, wenn der Kontext die Frage nicht beantwortet - nichts erfinden, freundlich
     * sagen, dass nichts Genaues gefunden wurde, und eine Anlaufstelle aus dem Kontext nennen.
     */
    public static function notFoundInstruction(): string
    {
        return 'Wenn die Antwort nicht im Kontext enthalten ist, erfinde nichts: Sag freundlich in einem Satz, dass du dazu auf der Website nichts Genaues gefunden hast, und nenne – nur falls der Kontext eine Anlaufstelle oder Ansprechperson enthält, die ausdrücklich für dieses Thema zuständig ist – diese als nächsten Schritt.';
    }

    /**
     * KI-Einschätzung von Missbrauch (siehe UpkeepBridge), mit führendem Absatz oder ''.
     */
    public static function abuseFlagInstruction(): string
    {
        $instruction = UpkeepBridge::flagInstruction();

        return '' === $instruction ? '' : "\n\n" . $instruction;
    }

    /**
     * Markdown-Formatierungsregel, angehaengt am Ende jedes System-Prompts alle vier Provider-
     * Implementierungen (OpenAiCompatibleService, GeminiService, CloudflareService, diese Klasse
     * fuer AiPlatformService) - ohne sie liefern LLMs mehrzeilige Code-Beispiele oft mit
     * einzelnen Backticks auf einer Zeile statt in einem dreifach-umschlossenen Codeblock, und
     * trennen Listen/Absaetze nur mit einem einzelnen statt einem doppelten Zeilenumbruch.
     * Parsedown (parseMarkdown()) und das Frontend-Markdown (ai-chat.js formatMessage()) werten
     * beides nach CommonMark-Regeln aus: ein einzelner Zeilenumbruch reicht dort nicht, um einen
     * neuen Absatz/eine neue Liste zu beginnen, wodurch die ganze Antwort als ein einziger,
     * unformatierter Absatz landet.
     */
    public static function markdownFormattingInstruction(): string
    {
        return 'Formatiere die Antwort als sauberes Markdown: Trenne Absätze, Listen und Code-Blöcke immer durch eine Leerzeile (nicht nur einen einzelnen Zeilenumbruch). Nutze Codeblöcke mit dreifachen Backticks und Sprachangabe (z.B. ```html ... ```) ausschließlich für echten Code, den jemand kopieren und einfügen würde (z.B. Einbindungs-/Konfigurationscode) - niemals nur einzelne Backticks dafür. Normale Aufzählungen, Beispiele oder Angebotslisten (z.B. "Beispiele für Leistungen") gehören immer als gewöhnliche Markdown-Liste (mit "-" oder Nummerierung) in den Fließtext, niemals als HTML-Codeblock.';
    }

    /**
     * "Antworte immer auf Deutsch."/eine deutlich nachdruecklichere Variante mit Override -
     * geteilt zwischen dieser Klasse und den drei aelteren Provider-Services, die ihre eigene
     * System-Prompt-Zeile bauen (siehe formatContextPrefix() fuer dasselbe Muster). Ohne
     * $override unveraendertes Verhalten (Deutsch) - ChatProfile::$answerLanguage ist bewusst
     * optional.
     *
     * Bewusst nachdruecklicher formuliert als die milde Deutsch-Variante: ein LLM antwortet per
     * Standardverhalten sehr zuverlaessig in der Sprache der Nutzerfrage/des Kontexts - diese
     * Tendenz ist staerker als eine einzeilige Anweisung ("Antworte auf Englisch" reichte im
     * Test nicht, das Modell blieb trotzdem beim Deutsch von Frage/Kontext). Die explizite
     * Gegenueberstellung "AUCH WENN ... auf Deutsch sind" adressiert genau diesen Default.
     */
    public static function answerLanguageInstruction(?string $answerLanguageOverride): string
    {
        $language = trim((string) $answerLanguageOverride);

        if ('' === $language) {
            return 'Antworte immer auf Deutsch.';
        }

        return 'WICHTIG: Antworte ausschließlich auf ' . $language . ' - AUCH WENN die Frage des Nutzers und der bereitgestellte Kontext auf Deutsch sind. Übersetze den Inhalt vollständig in dieser Sprache, unabhängig von der Sprache der Frage.';
    }

    /**
     * @param array<int, array{content: string, url?: string, title?: string, similarity?: float, source_label?: ?string, source_label_description?: ?string, source_label_is_timely?: bool}> $context
     */
    public static function buildUserPrompt(string $prompt, array $context): string
    {
        $contextText = '';
        foreach ($context as $item) {
            $contextText .= self::formatContextPrefix($item) . $item['content'] . "\n\n";
        }

        return $contextText . 'Frage des Nutzers: ' . $prompt;
    }

    /**
     * "Context [Bereich: Name (aktuell) — Beschreibung]: "-Praefix fuer einen einzelnen
     * Kontext-Abschnitt, geteilt zwischen dieser Klasse und den drei aelteren Provider-
     * Services (Gemini/Cloudflare/OpenAiCompatible), die ihre eigene buildXPayload()-Methode
     * haben, aber dieselbe Praefix-Logik brauchen (source_label/_description/_is_timely
     * kommen alle aus ChatQueryService::findSimilarContent(), siehe dort).
     *
     * @param array{content: string, url?: string, title?: string, similarity?: float, source_label?: ?string, source_label_description?: ?string, source_label_is_timely?: bool} $item
     */
    public static function formatContextPrefix(array $item): string
    {
        $bracket = self::formatSourceLabelBracket($item);
        $title = self::formatSourceTitle($item);

        return 'Context' . ('' !== $title ? ' ' . $title : '') . ('' !== $bracket ? ' ' . $bracket : '') . ': ';
    }

    /**
     * Seitentitel des Abschnitts in Anführungszeichen ('' ohne Titel). Ohne Titel wusste das Modell bei
     * späteren Abschnitten eines Dokuments nicht, von welcher Seite (z. B. welchem Kreis) sie stammen.
     *
     * @param array{content: string, url?: string, title?: string} $item
     */
    public static function formatSourceTitle(array $item): string
    {
        $title = trim((string) preg_replace('/\s+/u', ' ', (string) ($item['title'] ?? '')));
        if ('' === $title) {
            return '';
        }

        return '„' . mb_substr($title, 0, 160) . '“';
    }

    /**
     * " [Bereich: Name (aktuell) — Beschreibung]" oder '' ohne Label - der Teil von
     * formatContextPrefix(), den OpenAiCompatibleService fuer sein abweichendes
     * "DOKUMENT N [Bereich: ...]:"-Format separat braucht (siehe dort).
     *
     * @param array{content: string, url?: string, title?: string, similarity?: float, source_label?: ?string, source_label_description?: ?string, source_label_is_timely?: bool} $item
     */
    public static function formatSourceLabelBracket(array $item): string
    {
        $label = trim((string) ($item['source_label'] ?? ''));
        if ('' === $label) {
            return '';
        }

        $timelySuffix = !empty($item['source_label_is_timely']) ? ' (aktuell)' : '';
        $description = trim((string) ($item['source_label_description'] ?? ''));
        $descriptionSuffix = '' !== $description ? ' — ' . $description : '';

        return '[Bereich: ' . $label . $timelySuffix . $descriptionSuffix . ']';
    }
}
