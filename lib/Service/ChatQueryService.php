<?php

namespace FriendsOfRedaxo\AiChat\Service;

use FriendsOfRedaxo\AiChat\ContentProvider\ContentProviderRegistry;
use FriendsOfRedaxo\AiChat\ContentProvider\YformProfiles;
use FriendsOfRedaxo\AiChat\Db\VectorCapability;
use FriendsOfRedaxo\AiChat\Profile\ChatProfile;
use FriendsOfRedaxo\AiChat\Profile\ProfileRepository;
use FriendsOfRedaxo\AiChat\Profile\ProfileResolver;
use FriendsOfRedaxo\AiChat\Retrieval\BruteForceRetrieval;
use FriendsOfRedaxo\AiChat\Retrieval\HybridRrfRetrieval;
use FriendsOfRedaxo\AiChat\Retrieval\NativeVectorRetrieval;
use FriendsOfRedaxo\AiChat\Retrieval\RetrievalStrategyInterface;
use FriendsOfRedaxo\AiChat\Retrieval\VectorMath;
use rex;
use rex_addon;
use rex_addon_interface;
use rex_backend_login;
use rex_clang;
use rex_logger;
use rex_server;
use rex_file;
use rex_path;
use rex_sql;
use rex_user;

class ChatQueryService
{
    /**
     * Ab wie vielen Angriffsversuchen (Code-Injection + Prompt-Injection zusammen, siehe
     * combinedAttackStrikes()) die Konversation nicht mehr nur einzeln blockiert, sondern
     * ueber conversationClosingMessage() hoeflich beendet wird.
     */
    private const ATTACK_STRIKES_BEFORE_CLOSING = 3;

    public static function getAuthenticatedBackendUser(): ?rex_user
    {
        $currentUser = rex::getUser();
        if ($currentUser instanceof rex_user) {
            return $currentUser;
        }

        if (!rex_backend_login::hasSession()) {
            return null;
        }

        $backendUser = rex_backend_login::createUser();

        return $backendUser instanceof rex_user ? $backendUser : null;
    }

    /**
     * Wertet die globale IP-Testmodus-Einschraenkung aus (Einstellungen -> Zugriff,
     * "Erlaubte IPs") - von boot.php (Widget-Injektion) UND process() (server-seitige
     * Durchsetzung, siehe dort) genutzt, damit beide exakt dieselbe Regel anwenden statt
     * einer nur kosmetischen Pruefung beim Rendern.
     *
     * [0]=false: Feld ist leer, keine Einschraenkung aktiv - [1] ist dann bedeutungslos.
     * [0]=true, [1]=false: eine Einschraenkung ist konfiguriert, die aktuelle IP steht aber
     * NICHT auf der Liste - Chat/Suche muessen fuer diese Anfrage komplett blockiert werden.
     * [0]=true, [1]=true: Testmodus fuer DIESE Anfrage aktiv - die aktuelle IP ist erlaubt,
     * was zusaetzlich die "Sichtbar für"-Rolleneinschraenkung einzelner Profile umgeht (siehe
     * ProfileResolver::resolveForFrontend()'s $bypassViewerRoles) - genau der Fall, fuer den
     * das Feld gedacht ist: als Tester JEDES Profil sehen koennen, auch ein bewusst auf
     * "nur Redakteure/Admins" beschraenktes, ohne dafuer eingeloggt sein zu muessen.
     *
     * @return array{0: bool, 1: bool}
     */
    public static function resolveIpTestGate(): array
    {
        $allowedIps = trim((string) rex_addon::get('ai_chat')->getConfig('frontend_allowed_ips', ''));
        if ('' === $allowedIps) {
            return [false, false];
        }

        $ips = array_map('trim', explode(',', $allowedIps));
        $userIp = UpkeepBridge::clientIp();

        return [true, in_array($userIp, $ips, true)];
    }

    /**
     * @return array<string, mixed>|null Response to short-circuit with, or null if the request may proceed.
     */
    private function resolveFrontendAccessDenial(string $mode, ?ChatProfile $profile, string $requestedScope = ''): ?array
    {
        // Wer ueberhaupt sichtbar sein darf (Domain/Sprache/Rolle) entscheidet seit dem
        // Profil-Feature ausschliesslich ChatProfile::$viewerRoles/$targetMode - der
        // frueher hier zusaetzlich gepruefte globale "frontend_visibility"-Testmodus-
        // Schalter wurde dadurch vollstaendig abgeloest und ist aus den Einstellungen
        // entfernt (siehe pages/settings.access.php); ihn hier weiter auszuwerten wuerde
        // nur einen toten, nicht mehr einstellbaren Config-Wert reaktivieren.
        //
        // Seit der Hauptprofil-Entflechtung existiert kein globaler frontend_enabled/
        // frontend_search_enabled-Schalter mehr (jedes Profil traegt sein eigenes
        // chatEnabled/searchEnabled, Standard: aktiv) - ohne aufgeloestes Profil ist der
        // Zugriff daher schlicht verweigert, kein globaler Fallback mehr noetig.
        $featureEnabled = null !== $profile && ('search' === $mode ? $profile->searchEnabled : $profile->chatEnabled);

        // KI-Aufrufe aus dem Such-Fenster (scope=search: Antwort, Zusammenstellung, Chat im
        // Fenster) haengen an der Profil-Einstellung „KI im Such-Fenster“ (searchAiMode),
        // nicht am Chat-Widget: 'search' = keine KI, 'answer'/'chat' = erlaubt, solange die
        // Suche fuer das Profil aktiv ist.
        if ('search' !== $mode && 'search' === $requestedScope) {
            $featureEnabled = null !== $profile && $profile->searchEnabled && 'search' !== $profile->searchAiMode;
        }

        if ($featureEnabled) {
            return null;
        }

        if ($mode === 'search') {
            return [
                'mode' => 'search',
                'query' => '',
                'hits' => [],
                'total' => 0,
                'filters' => ['source_types' => []],
            ];
        }

        return [
            'answer' => '',
            'answer_text' => '',
            'follow_up_questions' => [],
        ];
    }

    /**
     * Spiegelt exakt die Domain-Ermittlung aus boot.php, damit die serverseitige
     * Neuzuordnung des Profils (siehe process()) dieselbe Domain sieht wie die
     * Widget-Injektion beim Seitenaufruf.
     */
    private static function resolveCurrentFrontendDomain(): ?\rex_yrewrite_domain
    {
        return YrewriteDomainResolver::getCurrentDomain();
    }

    /**
     * Waermt den Cache fuer JEDES aktivierte Profil mit eigenem Vorcaching auf (siehe
     * ChatProfile::$faqPrecacheEnabled/$faqPrecacheQuestions) - FAQ-Vorcaching ist seit der
     * Hauptprofil-Entflechtung profilgebunden, da unterschiedliche Profile auf dieselbe
     * Frage unterschiedliche Antworten liefern koennen (eigener Prompt/eigenes Wissen).
     *
     * @return array{prepared: int, processed: int, skipped: int, errors: int, error_details: list<string>}
     */
    public function warmupFaqCache(int $maxItems = 0): array
    {
        $profilesWithPrecache = array_values(array_filter(
            (new ProfileRepository())->getEnabled(),
            static fn (ChatProfile $profile): bool => $profile->faqPrecacheEnabled && [] !== $profile->faqPrecacheQuestions,
        ));

        if ([] === $profilesWithPrecache) {
            throw new \RuntimeException('Kein Profil hat FAQ-Vorcaching mit Fragen aktiviert. Bitte in einem Profil aktivieren (AI Chat → Profile).');
        }

        $stats = [
            'prepared' => 0,
            'processed' => 0,
            'skipped' => 0,
            'errors' => 0,
            'error_details' => [],
            'processed_questions' => [],
            'skipped_questions' => [],
        ];

        foreach ($profilesWithPrecache as $profile) {
            $questions = $profile->faqPrecacheQuestions;
            if ($maxItems > 0) {
                $questions = array_slice($questions, 0, max(0, $maxItems - $stats['prepared']));
            }
            $stats['prepared'] += count($questions);

            // Anfragen über den Bereich, in dem das Profil antworten darf: Such-Fenster („search“), wenn dort KI-Antworten
            // aktiv sind – sonst Chat-Widget („frontend“). Vorher immer „frontend“: Bei Profilen mit KI nur im Such-Fenster
            // (Chat aus) kam keine Antwort, der Vorrat blieb leer. Zwischenspeicher und Inhalte teilen sich beide Bereiche
            // (process() führt „search“ intern als „frontend“), daher genügt eine Antwort je Frage.
            $askScope = 'search' !== $profile->searchAiMode ? 'search' : 'frontend';

            foreach ($questions as $question) {
                // Zeitabhängige Fragen („Wann finden die nächsten …“) werden nie gecacht, also auch nicht vorbereitet
                if (!$this->isCacheableQuestion($question) || $this->hasExactCachedQuestion($question, 'frontend', $profile->id)) {
                    $stats['skipped']++;
                    $stats['skipped_questions'][] = $question;
                    continue;
                }
                $answered = false;
                try {
                    $result = $this->process([
                        'message' => $question,
                        'scope' => $askScope,
                        'mode' => 'chat',
                        'include_followups' => false,
                        'current_url' => null,
                        'profile_id' => $profile->id,
                    ], false);
                    $answered = '' !== trim((string) ($result['answer_text'] ?? ''));
                } catch (\Throwable $e) {
                    $stats['errors']++;
                    if (count($stats['error_details']) < 10) {
                        $stats['error_details'][] = $e->getMessage();
                    }
                    rex_logger::logException($e);
                }

                if ($answered) {
                    $stats['processed']++;
                    $stats['processed_questions'][] = $question;
                } else {
                    $stats['skipped']++;
                    $stats['skipped_questions'][] = $question;
                }

                if ($maxItems > 0 && $stats['processed'] + $stats['skipped'] >= $maxItems) {
                    break 2;
                }
            }
        }

        return $stats;
    }

    /**
     * @param array<string, mixed> $input
     * @param callable(string): void|null $onChunk
     * @return array<string, mixed>
     */
    public function process(array $input, bool $enforceOrigin = true, ?callable $onChunk = null): array
    {
        $message = (string) ($input['message'] ?? '');
        $requestedScope = strtolower((string) ($input['scope'] ?? 'frontend'));
        $scope = $requestedScope === 'search' ? 'frontend' : $requestedScope;
        $currentUrl = isset($input['current_url']) ? (string) $input['current_url'] : null;
        $history = $this->normalizeConversationHistory($input['history'] ?? []);
        $retrievalMessage = $this->buildConversationRetrievalQuery($message, $history);

        // IP-Testmodus (siehe resolveIpTestGate()) wird weiter unten, sobald $mode feststeht,
        // zusammen mit der uebrigen Frontend-Zugriffskontrolle durchgesetzt - hier schon
        // vorab ausgewertet, weil resolveForFrontend() direkt danach den Bypass braucht.
        [$ipGateConfigured, $ipAllowed] = self::resolveIpTestGate();
        $ipTestModeActive = $scope === 'frontend' && $ipGateConfigured && $ipAllowed;

        // Vom Client mitgeschicktes Profil (siehe boot.php: dort per ProfileResolver
        // fuer die aktuelle Domain/Sprache/Rolle aufgeloest) - steuert Wissens-Scope
        // (findSimilarContent) und optional einen eigenen System-Prompt/Anrede. Kein
        // Profil = unveraendertes Verhalten ueber den kompletten Shared Pool, wie vor
        // dem Profil-Feature.
        $profileId = isset($input['profile_id']) && '' !== (string) $input['profile_id'] ? (int) $input['profile_id'] : null;
        $profile = null !== $profileId ? (new ProfileRepository())->find($profileId) : null;

        // Sicherheitsgrenze: die mitgeschickte profile_id kommt vom Client und ist damit
        // manipulierbar. Fuer echte Besucher (kein authentifizierter Backend-Nutzer) wird
        // das Profil deshalb serverseitig NEU aufgeloest (exakt dieselbe Logik wie in
        // boot.php anhand der aktuellen Domain/Sprache/Rolle) statt der Client-Angabe
        // blind zu vertrauen - sonst koennte sich ein Besucher per manipulierter ID ein
        // fremdes Profil (andere Domain/Sprache, backend-only, deaktiviert) samt dessen
        // eigenem Prompt/Wissens-Scope erschleichen. Ein authentifizierter Backend-Nutzer
        // darf ein beliebiges Profil explizit waehlen (genutzt vom "Profil testen"-Dialog
        // in pages/profiles.php) - schickt er dagegen GAR KEINE profile_id (z.B. beim
        // Testen des echten Widgets auf AI Chat → Demos, das keine setzt), soll er
        // dasselbe automatisch aufgeloeste Profil sehen wie ein echter Besucher an seiner
        // Stelle - sonst wirkt profil-exklusiver Inhalt (PDFs/YForm) fuer jeden testenden
        // Admin faelschlich unauffindbar, obwohl er fuer echte Besucher funktioniert.
        if ($scope === 'frontend' && (null === self::getAuthenticatedBackendUser() || null === $profileId)) {
            // Fuer eine echte Besucherin bleibt $backendUser hier null (Rolle "visitor");
            // fuer einen testenden Backend-Nutzer ohne explizite profile_id wird stattdessen
            // dessen eigene Rolle (admin/editor) verwendet, damit auch ein nur fuer
            // Redakteure/Admins sichtbares Profil beim Testen korrekt matcht. $ipTestModeActive
            // umgeht zusaetzlich die "Sichtbar für"-Rolleneinschraenkung selbst (siehe
            // ProfileResolver) - eine zugelassene Test-IP soll jedes Profil sehen koennen.
            $profile = (new ProfileResolver())->resolveForFrontend(
                self::resolveCurrentFrontendDomain(),
                rex_clang::getCurrentId(),
                self::getAuthenticatedBackendUser(),
                $ipTestModeActive,
            );
        }

        $systemPromptOverride = $profile?->customPrompt;
        $addressingModeOverride = $profile?->addressingMode;
        $answerLanguageOverride = $profile?->answerLanguage;

        /** @var array<string, mixed>|null $personalization */
        $personalization = is_array($input['personalization'] ?? null) ? $input['personalization'] : null;
        // Jedes Profil traegt personalizationMode als echten, eigenstaendigen Wert (kein
        // globaler Fallback mehr seit der Hauptprofil-Entflechtung) - ohne aufgeloestes
        // Profil bleibt "off" der sichere Default.
        $configuredPersonalizationMode = null !== $profile ? $profile->personalizationMode : 'off';

        if ($requestedScope === 'search' || $configuredPersonalizationMode === 'off') {
            $personalization = null;
        } elseif (is_array($personalization)) {
            $mode = (string) ($personalization['mode'] ?? 'formal');
            $normalizedMode = $mode === 'informal' ? 'informal' : 'formal';

            $normalizedPersonalization = [
                'mode' => $normalizedMode,
            ];

            if (
                $normalizedMode === 'informal'
                && isset($personalization['name'])
                && is_string($personalization['name'])
                && trim($personalization['name']) !== ''
            ) {
                $normalizedPersonalization['name'] = trim((string) $personalization['name']);
            }

            $personalization = $normalizedPersonalization;
        }
        $mode = (string) ($input['mode'] ?? 'chat');
        $includeFollowUpQuestions = (bool) ($input['include_followups'] ?? true);

        // Frontend-Zugriffskontrolle server-seitig durchsetzen: die Settings-Schalter
        // (frontend_enabled/frontend_search_enabled) steuern sonst nur, ob das Widget
        // ins Markup injiziert wird. Ohne diesen Check ließe sich der Endpoint trotzdem
        // direkt aufrufen, selbst wenn Chat/Suche im Frontend deaktiviert ist. Wer
        // überhaupt sichtbar sein darf, ist bereits über die Profil-Neuzuordnung oben
        // (viewerRoles/targetMode/domains/clangs) durchgesetzt.
        //
        // IP-Testmodus greift davor: ist eine Einschraenkung konfiguriert und die aktuelle
        // IP steht NICHT auf der Liste, ist fuer nicht angemeldete Besucher hier komplett
        // Schluss - boot.php prueft das zwar bereits, verhindert damit aber nur die
        // Widget-Injektion ins Markup, nicht den direkten Aufruf dieses Endpunkts.
        if ($scope === 'frontend') {
            // Bots, Crawler und gesperrte IPs/User-Agents (BotGuard): stille Leerantwort wie beim
            // IP-Testmodus - keine KI-Anfrage, keine Suche, kein Statistik-Eintrag.
            $blockReason = null === self::getAuthenticatedBackendUser() && !$ipTestModeActive
                ? BotGuard::check(UpkeepBridge::clientIp(), rex_server('HTTP_USER_AGENT', 'string', ''))
                : null;
            $blockedClient = null !== $blockReason;
            // Gezielt gesperrte IPs/User-Agents protokolliert upkeep mit (nur Protokoll, keine Sperre);
            // gewöhnliche Bot-Kennungen (Suchmaschinen usw.) werden nicht gemeldet.
            if (in_array($blockReason, ['ip', 'user_agent'], true)) {
                UpkeepBridge::report('blocklist', 'low', 'AI Chat: gesperrte ' . ('ip' === $blockReason ? 'IP' : 'Kennung (User-Agent)'));
            }
            if ($blockedClient || ($ipGateConfigured && !$ipAllowed && null === self::getAuthenticatedBackendUser())) {
                if ($mode === 'search') {
                    return [
                        'mode' => 'search',
                        'query' => '',
                        'hits' => [],
                        'total' => 0,
                        'filters' => ['source_types' => []],
                    ];
                }

                return [
                    'answer' => '',
                    'answer_text' => '',
                    'follow_up_questions' => [],
                ];
            }

            $frontendDenial = $this->resolveFrontendAccessDenial($mode, $profile, $requestedScope);
            if ($frontendDenial !== null) {
                return $frontendDenial;
            }
        }

        if ($enforceOrigin) {
            $this->validateOrigin();
        }

        // Schnelle Suche (reine Datenbanksuche beim Tippen/Filtern) hat ein eigenes, großzügiges Kontingent – sonst
        // verbrauchten Tippen, Filterwechsel und Enter die Anfragen für KI-Antworten, und nach einer Minute Suchen kam
        // nur noch „Zu viele Anfragen“ (leere Trefferliste, Tippen ohne Wirkung).
        $isPlainSearch = 'search' === $mode && true !== ($input['extended'] ?? false);
        $this->checkRateLimit($isPlainSearch ? 'search' : '');

        $messageLengthGuard = $this->evaluateMessageLengthGuard($message);
        if ($messageLengthGuard['blocked']) {
            $warningText = $messageLengthGuard['message'];

            if ($mode === 'search') {
                return [
                    'mode' => 'search',
                    'query' => trim($message),
                    'hits' => [],
                    'total' => 0,
                    'filters' => [
                        'source_types' => [],
                    ],
                    'privacy_warning_message' => $warningText,
                    'ai_disabled_for_session' => false,
                    'privacy_strikes' => 0,
                ];
            }

            return [
                'answer' => $this->parseMarkdown($warningText),
                'answer_text' => $warningText,
                'follow_up_questions' => [],
                'security_warning' => true,
            ];
        }

        $codeInjectionGuard = $this->evaluateCodeInjectionGuard($message);
        if ($codeInjectionGuard['blocked']) {
            $warningText = $codeInjectionGuard['message'];

            if ($mode === 'search') {
                return [
                    'mode' => 'search',
                    'query' => trim($message),
                    'hits' => [],
                    'total' => 0,
                    'filters' => [
                        'source_types' => [],
                    ],
                    'privacy_warning_message' => $warningText,
                    'ai_disabled_for_session' => false,
                    'privacy_strikes' => 0,
                ];
            }

            return [
                'answer' => $this->parseMarkdown($warningText),
                'answer_text' => $warningText,
                'follow_up_questions' => [],
                'security_warning' => true,
            ];
        }

        $promptInjectionGuard = $this->evaluatePromptInjectionGuard($message);
        if ($promptInjectionGuard['blocked']) {
            $warningText = $promptInjectionGuard['message'];

            if ($mode === 'search') {
                return [
                    'mode' => 'search',
                    'query' => trim($message),
                    'hits' => [],
                    'total' => 0,
                    'filters' => [
                        'source_types' => [],
                    ],
                    'privacy_warning_message' => $warningText,
                    'ai_disabled_for_session' => false,
                    'privacy_strikes' => 0,
                ];
            }

            return [
                'answer' => $this->parseMarkdown($warningText),
                'answer_text' => $warningText,
                'follow_up_questions' => [],
                'security_warning' => true,
            ];
        }

        // Sinnlose Chat-Anfragen (siehe looksLikeNonsenseQuery()) sollen die KI nicht
        // belasten - gilt hier fuer scope=frontend (Website-Besucher, inkl. des mode=chat-
        // Aufrufs, den ai-search.js bei treffer-loser Suche selbst absetzt, siehe
        // fetchChatAnswer()/nonsense_query weiter unten in search()). Nur mode=chat, nicht
        // mode=search: Suche selbst ruft ohnehin keine KI auf (reines SQL-LIKE-Matching),
        // Kauderwelsch liefert dort einfach 0 Treffer, kein Grund zu blockieren.
        if ($scope === 'frontend' && $mode === 'chat' && $this->looksLikeNonsenseQuery($message)) {
            $clarification = 'Entschuldigung, das konnte ich nicht recht verstehen. Können Sie Ihre Frage etwas genauer formulieren?';

            return [
                'answer' => $this->parseMarkdown($clarification),
                'answer_text' => $clarification,
                'follow_up_questions' => [],
            ];
        }

        $spamGuard = $this->evaluateSpamGuard($message);
        if ($spamGuard['blocked']) {
            $warningText = $spamGuard['message'];

            if ($mode === 'search') {
                return [
                    'mode' => 'search',
                    'query' => trim($message),
                    'hits' => [],
                    'total' => 0,
                    'filters' => [
                        'source_types' => [],
                    ],
                    'privacy_warning_message' => $warningText,
                    'ai_disabled_for_session' => false,
                    'privacy_strikes' => 0,
                ];
            }

            return [
                'answer' => $this->parseMarkdown($warningText),
                'answer_text' => $warningText,
                'follow_up_questions' => [],
                'security_warning' => true,
            ];
        }

        $privacyGuard = $this->evaluatePrivacyGuard($message, $mode);
        if ($privacyGuard['blocked']) {
            $warningText = $privacyGuard['message'];

            if ($mode === 'search') {
                return [
                    'mode' => 'search',
                    'query' => trim($message),
                    'hits' => [],
                    'total' => 0,
                    'filters' => [
                        'source_types' => [],
                    ],
                    'privacy_warning_message' => $warningText,
                    'ai_disabled_for_session' => $privacyGuard['disabled'],
                    'privacy_strikes' => $privacyGuard['strikes'],
                ];
            }

            return [
                'answer' => $this->parseMarkdown($warningText),
                'answer_text' => $warningText,
                'follow_up_questions' => [],
                'privacy_warning' => true,
                'ai_disabled_for_session' => $privacyGuard['disabled'],
                'privacy_strikes' => $privacyGuard['strikes'],
            ];
        }

        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }

        if ($message === '') {
            return ['answer' => ''];
        }

        if ($this->isStatsLoggingEnabled()) {
            $this->recordUsageStat($mode, $scope, $message, 'request_started', 0, $profile?->id);
        }

        $showSources = $this->isShowSourcesEnabled($profile);

        $aiService = AiServiceFactory::create();
        $hasPreviousUserMessage = false;
        foreach ($history as $historyEntry) {
            if ($historyEntry['role'] === 'user') {
                $hasPreviousUserMessage = true;
                break;
            }
        }
        $faqPrecacheEnabled = !$hasPreviousUserMessage && null !== $profile && $profile->faqPrecacheEnabled;

        if ($mode === 'search') {
            $result = $this->search($message, $input, $scope, $profile, $aiService);
            $hits = is_array($result['hits'] ?? null) ? count($result['hits']) : 0;
            $status = $hits > 0 ? 'search_hit' : 'search_no_result';

            // Tippfehler: Woerter, die auf der Website nirgends vorkommen („Futsall“, „Kemepn“), gegen den
            // Wortschatz der Website pruefen und mit der korrigierten Anfrage suchen – auch wenn die
            // falsch geschriebene Anfrage zufaellig ein paar (meist unpassende) Treffer hat. Findet die
            // korrigierte Anfrage etwas, gilt sie; das Frontend sagt das und bietet die Suche nach dem
            // Original an (exact=true). Gezaehlt als 'search_corrected' – keine fehlenden Inhalte.
            if (true !== ($input['exact'] ?? false)) {
                $corrected = $this->correctSearchQuery($message, $this->searchSourceTypes($scope, $profile));
                if (null !== $corrected) {
                    $retry = $this->search($corrected, $input, $scope, $profile, $aiService);
                    $retryHits = is_array($retry['hits'] ?? null) ? count($retry['hits']) : 0;
                    if ($retryHits > 0) {
                        $result = ['corrected_from' => $message] + $retry;
                        $hits = $retryHits;
                        $status = 'search_corrected';
                    }
                }
            }
            if ($this->isStatsLoggingEnabled()) {
                $this->recordUsageStat('search', $scope, $message, $status, $hits, $profile?->id);
            }

            // KI-Hilfe bei treffer-loser Suche uebernimmt bereits ai-search.js
            // (shouldAskChatForEmptyResults() -> fetchChatAnswer(), ein regulaerer
            // mode=chat-Aufruf mit voller RAG-Suche+KI-Antwort - siehe dort). Ein
            // zusaetzlicher KI-Aufruf HIER waere ein zweiter, ungenutzter API-Call auf jede
            // treffer-lose Suche. Was hier bewusst zusaetzlich passiert: eine offensichtlich
            // sinnlose Anfrage (siehe looksLikeNonsenseQuery()) wird markiert, damit das
            // Frontend den KI-Fallback fuer SOLCHE Anfragen erst gar nicht anstoesst - die
            // eigentliche Absicherung gegen sinnlose/angreifende Anfragen an die KI selbst
            // liegt im gemeinsamen Guard oben in process() (gilt fuer Chat UND Suche
            // gleichermassen, da beide ueber process() laufen).
            if (0 === $hits && $this->looksLikeNonsenseQuery($message)) {
                $result['nonsense_query'] = true;
            }

            return $result;
        }

        // Asynchroner Folgeaufruf zu mode=search (siehe dortiges 'summary_available'):
        // ai-search.js zeigt die Trefferliste sofort an und holt die KI-Zusammenstellung erst
        // DANACH separat nach, damit eine Suche nicht mehr auf einen kompletten KI-Aufruf warten
        // muss, bevor ueberhaupt Treffer sichtbar werden. $input['hits'] sind dieselben Treffer,
        // die der Client bereits aus der mode=search-Antwort hat (title/snippet/label/url) -
        // spart eine erneute Datenbank-Suche fuer denselben Query hier.
        if ($mode === 'search_summary') {
            $summaryHits = [];
            foreach (is_array($input['hits'] ?? null) ? $input['hits'] : [] as $hit) {
                if (is_array($hit)) {
                    $summaryHits[] = $hit;
                }
            }

            return ['summary' => $this->buildSearchSummary($message, $summaryHits, $aiService)];
        }

        if ($mode === 'followups') {
            $answerForFollowups = (string) ($input['answer'] ?? '');
            $followUpQuestions = [];

            if ($scope === 'frontend' && (null !== $profile && $profile->suggestFollowupQuestions)) {
                try {
                    $followUpQuestions = $this->generateFollowUpQuestions($aiService, $message, $answerForFollowups, $scope, $answerLanguageOverride);
                } catch (\Exception $e) {
                    // Folgefragen sind optional.
                }
            }

            return ['follow_up_questions' => $followUpQuestions];
        }

        $userEmbedding = $aiService->getEmbedding(QueryEmbedding::prepare($retrievalMessage));

        // Trigger VOR der Antwortgenerierung pruefen (nicht erst danach, siehe unten) - ein
        // Treffer zaehlt als eigene, verlaessliche Antwortquelle: er darf sowohl den
        // "reicht der Kontext nicht"-Fallback unten verhindern (der Trigger beantwortet die
        // Frage ja gerade, auch wenn der RAG-Kontext dazu duenn ist) als auch der KI per
        // Prompt-Hinweis mitteilen, dass es dazu bereits einen Extra-Block gibt - sonst
        // behauptet die KI mangels eigenem Wissen faelschlich, ihr fehle die Information,
        // obwohl direkt im Anschluss der (unveraendert woertlich angehaengte, siehe unten)
        // Trigger-Inhalt mit genau dieser Information folgt.
        $triggerContent = $this->checkTriggers($message, $profile);

        $answer = '';
        $fromCache = false;

        if ($faqPrecacheEnabled && $this->isCacheableQuestion($message)) {
            $cachedAnswer = $this->findCachedAnswer($userEmbedding, $scope, $profile->id, $message);
            if ($cachedAnswer) {
                $answer = $cachedAnswer;
                $fromCache = true;
            }
        }

        if (!$fromCache) {
            $ragResults = (int) rex_addon::get('ai_chat')->getConfig('rag_results', 3);
            $context = $this->findSimilarContent($userEmbedding, $ragResults, $scope, $currentUrl, $retrievalMessage, $profile);
            $context = $this->ensureForcalContextForIntent($context, $retrievalMessage, $scope, $ragResults);
            $context = $this->ensureProviderContextByKeyword($context, $retrievalMessage, $scope, $ragResults);
            $context = $this->ensureKeywordMatchedContext($context, $retrievalMessage, $scope, $profile, $ragResults);
            $context = $this->markPastDates($context);

            $sufficientContext = $this->hasSufficientAnswerContext($context, $retrievalMessage);
            $this->logRetrievalDebug($scope, $profile?->id, $retrievalMessage, $context, $sufficientContext);

            if ($triggerContent === '' && !$sufficientContext) {
                // eigener Status: Frage ohne passende Inhalte im Index – zeigt Luecken („Ohne Ergebnis“ in der Statistik)
                if ($this->isStatsLoggingEnabled()) {
                    $this->recordUsageStat('chat', $scope, $message, 'chat_no_context', 0, $profile?->id);
                }
                $answer = $this->buildInsufficientContextAnswer();
                $answer = $this->normalizeAnswerMarkdown($answer);
                $answerHtml = $this->parseMarkdown($answer);

                return [
                    'answer' => $answerHtml,
                    'answer_text' => strip_tags($answer),
                    'follow_up_questions' => [],
                ];
            }

            $modelPrompt = $this->buildConversationPrompt($message, $history);
            $providerInstructions = $this->getProviderInstructionsForContext($context);
            if ($providerInstructions !== '') {
                $modelPrompt .= "\n\nProvider-Hinweise:\n" . $providerInstructions;
            }
            if ($triggerContent !== '') {
                // Der hinterlegte Zusatzinhalt (Trigger) ist geprueft und wird unter der Antwort
                // woertlich angezeigt. Die KI bekommt ihn mit, damit sie die Frage direkt damit
                // beantwortet - frueher sollte sie nur „Details folgen im Anschluss“ schreiben,
                // was Antworten wie „Die Adresse folgt im naechsten Abschnitt“ erzeugte.
                $modelPrompt .= "\n\nGeprüfte Information (wird unter deiner Antwort zusätzlich angezeigt):\n"
                    . strip_tags($triggerContent)
                    . "\n\nBeantworte die Frage direkt und kurz mit diesen Angaben (z. B. Anschrift, Zeiten oder "
                    . 'Telefonnummer nennen, wenn danach gefragt ist). Verweise nicht auf Abschnitte, „unten“ oder '
                    . '„im Anschluss“, und behaupte nicht, dass dir Informationen fehlen.';
            }

            if ($onChunk !== null && method_exists($aiService, 'generateAnswerStream')) {
                // Eine Missbrauchs-Markierung der KI ([[flag:…]]) darf den Besucher nie erreichen
                [$filteredChunk, $finishStream] = UpkeepBridge::filterStream($onChunk);
                $answer = $aiService->generateAnswerStream($modelPrompt, $context, $scope, $personalization, $systemPromptOverride, $addressingModeOverride, $filteredChunk, $answerLanguageOverride);
                $finishStream();
            } else {
                $answer = $aiService->generateAnswer($modelPrompt, $context, $scope, $personalization, $systemPromptOverride, $addressingModeOverride, $answerLanguageOverride);
            }

            // KI-Einschätzung: Markierung entfernen und (je nach Einstellung) an upkeep melden.
            // Markierte Antworten (Ablehnungen) werden weder gecacht noch mit Quellen versehen.
            [$abuseFlag, $answer] = UpkeepBridge::extractFlag((string) $answer);
            if (null !== $abuseFlag) {
                if ($scope === 'frontend' && null === self::getAuthenticatedBackendUser()) {
                    UpkeepBridge::reportFlag($abuseFlag);
                }
                if ($this->isStatsLoggingEnabled()) {
                    $this->recordUsageStat('chat', $scope, $message, 'chat_flagged', 0, $profile?->id);
                }
                $answer = $this->normalizeAnswerMarkdown(trim($answer));

                return [
                    'answer' => $this->parseMarkdown($answer),
                    'answer_text' => strip_tags($answer),
                    'follow_up_questions' => [],
                ];
            }

            $answer = $this->removeUnverifiedLinks((string) $answer, $context, $triggerContent);
            $answer = $this->appendSourcesFromContext($answer, $context, $retrievalMessage, $scope, $showSources);

            // Vor dem Cachen bereinigen (nicht erst am Ende von process(), siehe dortiger
            // zweiter Aufruf) - sonst landet ein einmal geleaktes "[Bereich: ...]"-Label oder
            // eine unerwuenschte Begruessung dauerhaft IM Cache-Eintrag selbst (sichtbar u.a.
            // im Cache-Fragen-Backend), auch wenn die eigentliche Auslieferung an Besucher
            // durch den spaeteren Aufruf ohnehin schon sauber war.
            $answer = $this->removeUnwantedGreetingPrefix($answer, $scope);
            $answer = $this->removeLeakedContextLabel($answer);

            if ($faqPrecacheEnabled && $this->isCacheableQuestion($message)) {
                $this->cacheAnswer($message, $userEmbedding, $answer, $scope, $profile->id);
            }
        } elseif ($showSources) {
            // Cached answers can contain stale source blocks from older context.
            // Rebuild displayed sources from the current retrieval context.
            $answer = $this->removeSourcesSection($answer);
            $ragResults = (int) rex_addon::get('ai_chat')->getConfig('rag_results', 3);
            $context = $this->findSimilarContent($userEmbedding, $ragResults, $scope, $currentUrl, $retrievalMessage, $profile);
            $context = $this->ensureForcalContextForIntent($context, $retrievalMessage, $scope, $ragResults);
            $context = $this->ensureProviderContextByKeyword($context, $retrievalMessage, $scope, $ragResults);
            $context = $this->ensureKeywordMatchedContext($context, $retrievalMessage, $scope, $profile, $ragResults);
            $answer = $this->appendSourcesFromContext($answer, $context, $retrievalMessage, $scope, $showSources);
        }

        if (!$showSources) {
            $answer = $this->removeSourcesSection($answer);
        }

        if ($triggerContent !== '') {
            $answer .= "\n\n" . $triggerContent;
        }

        $answer = $this->removeUnwantedGreetingPrefix($answer, $scope);
        $answer = $this->removeLeakedContextLabel($answer);

        if ($this->isStatsLoggingEnabled()) {
            $status = trim((string) $answer) === '' ? 'chat_no_answer' : 'chat_answer';
            $this->recordUsageStat('chat', $scope, $message, $status, 0, $profile?->id);
        }

        $answer = $this->normalizeAnswerMarkdown($answer);
        $answerHtml = $this->parseMarkdown($answer);

        $followUpQuestions = [];
        if ($scope === 'frontend' && $includeFollowUpQuestions && (null !== $profile && $profile->suggestFollowupQuestions)) {
            try {
                $followUpQuestions = $this->generateFollowUpQuestions($aiService, $message, $answer, $scope, $answerLanguageOverride);
            } catch (\Exception $e) {
                // Folgefragen sind optional.
            }
        }

        return [
            'answer' => $answerHtml,
            'answer_text' => strip_tags($answer),
            'follow_up_questions' => $followUpQuestions,
        ];
    }

    /**
     * @param mixed $rawHistory
     * @return list<array{role: 'user'|'assistant', text: string}>
     */
    private function normalizeConversationHistory(mixed $rawHistory): array
    {
        if (!is_array($rawHistory)) {
            return [];
        }

        $history = [];
        foreach (array_slice($rawHistory, -6) as $entry) {
            if (!is_array($entry)) {
                continue;
            }

            $role = (string) ($entry['role'] ?? '');
            $text = $entry['text'] ?? '';
            if (!in_array($role, ['user', 'assistant'], true) || !is_string($text)) {
                continue;
            }

            $text = html_entity_decode(strip_tags($text), ENT_QUOTES | ENT_HTML5, 'UTF-8');
            $text = preg_replace('/\s+/u', ' ', trim($text)) ?? '';
            if ($text === '') {
                continue;
            }

            $history[] = [
                'role' => $role,
                'text' => mb_substr($text, 0, 1200),
            ];
        }

        return $history;
    }

    /**
     * @param list<array{role: 'user'|'assistant', text: string}> $history
     */
    private function buildConversationRetrievalQuery(string $message, array $history): string
    {
        if ($history === []) {
            return $message;
        }

        $turns = [];
        foreach (array_slice($history, -4) as $entry) {
            $turns[] = ($entry['role'] === 'user' ? 'Nutzer' : 'Assistent') . ': ' . $entry['text'];
        }

        return "Aktuelle Frage: {$message}\n\nVorheriger Gesprächskontext:\n" . implode("\n", $turns);
    }

    /**
     * @param list<array{role: 'user'|'assistant', text: string}> $history
     */
    private function buildConversationPrompt(string $message, array $history): string
    {
        if ($history === []) {
            return $message;
        }

        $turns = [];
        foreach ($history as $entry) {
            $turns[] = ($entry['role'] === 'user' ? 'Nutzer' : 'Assistent') . ': ' . $entry['text'];
        }

        return "Berücksichtige den bisherigen Gesprächskontext. Beziehe Fürwörter und Verweise wie „diese Personen“ auf die zuvor genannten Inhalte.\n\n"
            . "Bisheriger Gesprächsverlauf:\n" . implode("\n", $turns)
            . "\n\nAktuelle Nutzerfrage: {$message}";
    }

    /**
     * @return string[]
     */
    private function generateFollowUpQuestions(AiServiceInterface $aiService, string $userMessage, string $answer, string $scope, ?string $answerLanguageOverride = null): array
    {
        $language = trim((string) $answerLanguageOverride);
        $languageInstruction = '' !== $language ? $language : 'Deutsch';
        $prompt = "Generiere exakt 2-3 kurze, natürliche Folgefragen auf {$languageInstruction}, die ein Nutzer nach dieser Konversation stellen könnte.\n\n"
            . "Nutzerfrage: " . $userMessage . "\n"
            . "Antwort (Auszug): " . mb_substr(strip_tags($answer), 0, 500) . "\n\n"
            . "Antworte NUR mit einem JSON-Array der Fragen, ohne weiteren Text. Beispiel: [\"Frage 1?\", \"Frage 2?\"]";

        $raw = $aiService->generateAnswer($prompt, [], $scope, null);

        if (preg_match('/\[.*\]/s', $raw, $m)) {
            /** @var mixed $decoded */
            $decoded = json_decode($m[0], true);
            if (is_array($decoded)) {
                $questions = [];
                foreach ($decoded as $q) {
                    if (is_string($q) && trim($q) !== '') {
                        $questions[] = trim($q);
                    }
                }

                return array_slice($questions, 0, 3);
            }
        }

        return [];
    }

    private function checkTriggers(string $message, ?ChatProfile $profile): string
    {
        $sql = rex_sql::factory();
        $triggers = $sql->getArray(
            'SELECT keyword, content FROM ' . rex::getTable('ai_chat_triggers') . ' WHERE profile_id IS NULL OR profile_id = ?',
            [$profile?->id ?? 0], // @phpstan-ignore nullsafe.neverNull (Methode ist ueber ihre Signatur hinaus mit $profile=null aufrufbar, PHPStans Call-Site-Inferenz fuer diese private Methode ist hier widerspruechlich - siehe Zeilen 584/633 fuer denselben Fall ohne diese Inferenz)
        );

        $append = '';
        foreach ($triggers as $trigger) {
            if (self::triggerMatches((string) $trigger['keyword'], $message)) {
                $append .= "\n\n" . (string) $trigger['content'];
            }
        }

        return $append;
    }

    /**
     * Ein Trigger kann mehrere Stichwörter haben (durch Komma oder Zeilenumbruch getrennt).
     * Ein Stichwort trifft nur am Wortanfang (ohne Groß-/Kleinschreibung) - „Kreis“ trifft
     * „Kreisliga“ und „Fußballkreis“ nicht mitten im Wort wie früher („Weißkreis“), ein
     * „*“ am Anfang erlaubt wieder Treffer mitten im Wort („*kreis“).
     */
    public static function triggerMatches(string $keywords, string $message): bool
    {
        foreach (preg_split('/[,\n]+/u', $keywords) ?: [] as $keyword) {
            $keyword = trim($keyword);
            if ('' === $keyword || '*' === $keyword) {
                continue;
            }
            $anywhere = str_starts_with($keyword, '*');
            $pattern = ($anywhere ? '' : '(?<![\\p{L}\\p{N}])') . preg_quote(ltrim($keyword, '*'), '/');
            if (1 === preg_match('/' . $pattern . '/iu', $message)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param float[] $userEmbedding
        * @return array<int, array{content: string, url: string, title: string, similarity: float, source_type: string, source_id: string, image_url?: ?string}>
     */
    private function findSimilarContent(array $userEmbedding, int $limit = 3, string $scope = 'frontend', ?string $currentUrl = null, string $message = '', ?ChatProfile $profile = null): array
    {
        $candidateLimit = $this->getRagCandidateLimit($limit, $currentUrl !== null && $currentUrl !== '');

        [$whereSql, $params, $ok] = $this->buildScopeVisibilityWhere($scope, $profile);
        if (!$ok) {
            rex_logger::logError(E_USER_WARNING, 'AiChat API: Unknown scope "' . $scope . '". Returning empty result.', __FILE__, __LINE__);
            return [];
        }

        // Fuer den "aktuelle Seite"-Fokus unten weiterhin benoetigt (Provider-Inhalte sollen
        // auch bei aktivem Seiten-Fokus global sichtbar bleiben, nicht nur von der aktuellen URL).
        $frontendProviderTypes = $scope === 'frontend' ? array_values(array_unique(array_merge(
            $this->getEnabledFrontendProviderSourceTypes(),
            $this->getProfileExclusiveSourceTypes($profile),
        ))) : [];

        if ($currentUrl) {
            $path = parse_url($currentUrl, PHP_URL_PATH);
            if ($path) {
                if ($scope === 'frontend' && $frontendProviderTypes !== []) {
                    // Keep current-page focus for page content, but always allow enabled provider content globally.
                    $whereSql .= ' AND (source_type IN (' . implode(', ', array_fill(0, count($frontendProviderTypes), '?')) . ') OR url LIKE ?)';
                    $params = array_merge($params, $frontendProviderTypes);
                    $params[] = '%' . $path . '%';
                } else {
                    $whereSql .= ' AND url LIKE ?';
                    $params[] = '%' . $path . '%';
                }
            }
        }

        // Strategie einmal pro Aufruf waehlen: Hybrid-Search (RRF), natives MariaDB-
        // Vektor-Retrieval oder die immer verfuegbare PHP-Brute-Force-Variante (siehe
        // resolveRetrievalStrategy()). Alle drei bekommen exakt dasselbe WHERE-Fragment,
        // damit Scope-/Profil-/URL-Filterung nicht unabhaengig voneinander gepflegt
        // werden muss. $message wird nur von HybridRrfRetrieval genutzt (Volltext-
        // Ranking), die anderen beiden ignorieren den Parameter.
        $strategy = $this->resolveRetrievalStrategy();
        $results = $strategy->findCandidates($userEmbedding, $whereSql, $params, $candidateLimit, $message);

        // Fast leere Abschnitte (nur eine Web-Adresse, eine Bildunterschrift) tragen nichts zur Antwort bei,
        // landen bei kurzen Anfragen aber oft weit vorn
        $results = array_values(array_filter($results, static fn (array $r): bool => !self::isNearlyEmptyContent((string) ($r['content'] ?? ''))));

        $labelDescriptions = $this->buildSourceLabelDescriptions($profile);
        $timelyLabels = $this->buildTimelyLabelSet($profile);
        $isRecencyQuery = $timelyLabels !== [] && $this->looksLikeRecencyQuery($message);

        foreach ($results as &$result) {
            if ($result['source_type'] === 'forcal_entry') {
                $nextSummary = $this->getForcalNextOccurrenceSummaryBySourceId($result['source_id'], $this->hasForcalPastIntent($message));
                if ($nextSummary !== '') {
                    $result['content'] .= "\n\n" . $nextSummary;
                }
            }

            $resultLabel = trim((string) ($result['source_label'] ?? ''));
            $result['source_label_description'] = '' !== $resultLabel ? ($labelDescriptions[$resultLabel] ?? null) : null;
            $isTimely = '' !== $resultLabel && isset($timelyLabels[$resultLabel]);
            $result['source_label_is_timely'] = $isTimely;

            // Nutzer fragt erkennbar nach Aktuellem/Neuestem und mindestens ein als "aktuell"
            // markierter Bereich existiert (ChatProfile::$sitemapGroups) - hebt dessen Score
            // gezielt an, damit z.B. News-Inhalte einen breiteren "Allgemein"-Bereich nicht
            // automatisch verlieren, nur weil sie inhaltlich etwas weniger textaehnlich sind.
            if ($isRecencyQuery && $isTimely) {
                $result['similarity'] = min(1.0, (float) $result['similarity'] + 0.15);
            }

            // Datierte Inhalte (News, Datensätze - nicht Seiten, die als aktueller Stand gelten):
            // Datum in den Kontext und ältere Einträge abwerten. Sonst gab die KI z. B. eine
            // Schließung der Geschäftsstelle aus einer Meldung von 2021 als aktuell aus.
            $dated = $this->datedContextInfo($result);
            if (null !== $dated) {
                $result['content'] = 'Stand: ' . $dated['date'] . "\n" . $result['content'];
                $result['similarity'] = (float) $result['similarity'] * $dated['factor'];
            }
        }
        unset($result);

        usort($results, static fn (array $a, array $b): int => $b['similarity'] <=> $a['similarity']);

        // Titel-Dedupe ZUSAETZLICH zur Source-Dedupe: mehrere Seiten mit erkennbar demselben
        // Titel (z.B. eine jaehrlich wiederholte Ankuendigung wie "KLXM macht Weihnachtsferien",
        // jedes Jahr eine eigene URL/eigener source_id) sind embedding-technisch sich selbst so
        // aehnlich, dass sie sonst mehrere/alle Top-K-Plaetze belegen - ohne Titel-Dedupe bliebe
        // dann kein Platz mehr fuer inhaltlich verschiedene, eigentlich relevantere Kandidaten
        // (siehe Nutzer-Report: "Referenzen"-Anfrage lieferte 3x dieselbe Ankuendigung statt
        // echter Projekt-Referenzen). $results ist bereits nach Similarity sortiert, die erste
        // (beste) Instanz je Titel bleibt erhalten.
        // Re-Ranking (siehe rerankResults()) braucht einen breiteren Kandidaten-Pool als die
        // eigentlich gewuenschte Trefferzahl, um daraus ueberhaupt sinnvoll neu sortieren zu
        // koennen - ohne Re-Ranking bleibt es beim bisherigen Verhalten (Pool == $limit).
        $candidateCutoff = $this->isRerankEnabled() ? max($limit, $this->getRerankCandidateCount()) : $limit;

        $uniqueResults = [];
        $seenSources = [];
        $seenTitles = [];
        foreach ($results as $result) {
            $sourceKey = $result['source_type'] . '|' . $result['source_id'];
            if (isset($seenSources[$sourceKey])) {
                continue;
            }

            $titleKey = mb_strtolower(trim($result['title']));
            if ('' !== $titleKey && isset($seenTitles[$titleKey])) {
                continue;
            }

            $seenSources[$sourceKey] = true;
            if ('' !== $titleKey) {
                $seenTitles[$titleKey] = true;
            }
            $uniqueResults[] = $result;

            if (count($uniqueResults) >= $candidateCutoff) {
                break;
            }
        }

        $uniqueResults = $this->trimLowSignalResults($uniqueResults, $candidateCutoff);

        // HybridRrfRetrieval hat Volltext- und Vektor-Ranking bereits SQL-seitig fusioniert -
        // die PHP-Heuristik in rerankResults() (normalisierte Similarity + grober
        // Wort-Ueberdeckungs-Zaehler) wuerde darauf nur ein zweites, redundantes
        // Re-Ranking mit schwaecheren Signalen legen.
        if (!$strategy instanceof HybridRrfRetrieval && $this->isRerankEnabled() && count($uniqueResults) > $limit) {
            $uniqueResults = $this->rerankResults($uniqueResults, $message);
        }

        return array_slice($uniqueResults, 0, $limit);
    }

    /**
     * Datum und Alters-Faktor fuer datierte Kontext-Abschnitte (alles ausser Artikeln/Sitemap-
     * Seiten). Bis ein Jahr unveraendert, danach je Jahr 7 % weniger, hoechstens 30 %.
     *
     * @param array<string, mixed> $result
     * @return array{date: string, factor: float}|null
     */
    private function datedContextInfo(array $result): ?array
    {
        $type = (string) ($result['source_type'] ?? '');
        $raw = trim((string) ($result['updatedate'] ?? ''));
        if ('' === $raw || in_array($type, ['article', 'sitemap_url'], true)) {
            return null;
        }
        $ts = strtotime($raw);
        if (false === $ts || $ts <= 0) {
            return null;
        }
        $years = max(0.0, (time() - $ts) / (365.25 * 86400));
        $factor = $years <= 1.0 ? 1.0 : max(0.7, 1.0 - 0.07 * ($years - 1.0));

        // Nennt der Abschnitt Termine (TT.MM.JJJJ oder „1. Januar 2026“) und liegen ALLE in der
        // Vergangenheit, beschreibt er Vergangenes (Winterpause, Anmeldeschluss …) - abwerten.
        $content = (string) ($result['content'] ?? '');
        $months = ['januar' => 1, 'februar' => 2, 'märz' => 3, 'maerz' => 3, 'april' => 4, 'mai' => 5, 'juni' => 6, 'juli' => 7, 'august' => 8, 'september' => 9, 'oktober' => 10, 'november' => 11, 'dezember' => 12];
        $found = [];
        if (preg_match_all('/\b(\d{1,2})\.(\d{1,2})\.(20\d{2})\b/', $content, $m, PREG_SET_ORDER)) {
            foreach ($m as $d) {
                $found[] = mktime(23, 59, 59, (int) $d[2], (int) $d[1], (int) $d[3]);
            }
        }
        if (preg_match_all('/\b(\d{1,2})\.\s*(' . implode('|', array_keys($months)) . ')\s+(20\d{2})\b/iu', $content, $m, PREG_SET_ORDER)) {
            foreach ($m as $d) {
                $found[] = mktime(23, 59, 59, $months[mb_strtolower($d[2])], (int) $d[1], (int) $d[3]);
            }
        }
        $found = array_filter($found, static fn ($t): bool => false !== $t && $t > 0);
        if ([] !== $found && max($found) < time()) {
            $factor *= 0.8;
        }

        return ['date' => date('d.m.Y', $ts), 'factor' => $factor];
    }

    /**
     * Baut das Scope-/Profil-Sichtbarkeits-WHERE, das findSimilarContent() UND
     * ensureKeywordMatchedContext() identisch brauchen (letztere darf keinesfalls andere
     * Zeilen sehen als die eigentliche Vektorsuche - sonst koennte per Keyword-Fallback
     * exklusiver Inhalt eines FREMDEN Profils in die Antwort gelangen). Der aktuelle-Seite-
     * Fokus (url LIKE) ist bewusst NICHT Teil davon, siehe Aufrufer.
     *
     * @return array{0: string, 1: list<mixed>, 2: bool} [whereSql, params, "scope war bekannt"]
     */
    private function buildScopeVisibilityWhere(string $scope, ?ChatProfile $profile): array
    {
        $whereSql = '';
        $params = [];

        if ($scope === 'frontend') {
            // getEnabledFrontendProviderSourceTypes() liest nur die globale Shared-Pool-
            // Freigabe - getProfileExclusiveSourceTypes() ergaenzt Quellen, die ein Profil
            // exklusiv fuer sich selbst gewaehlt hat (PDFs/YForm), unabhaengig davon (siehe
            // dortiger Kommentar; identisches Muster wie in search()).
            $frontendProviderTypes = array_values(array_unique(array_merge(
                $this->getEnabledFrontendProviderSourceTypes(),
                $this->getProfileExclusiveSourceTypes($profile),
            )));
            $frontendTypes = array_values(array_unique(array_merge(['article', 'sitemap_url'], $frontendProviderTypes)));
            $whereSql = 'source_type IN (' . implode(', ', array_fill(0, count($frontendTypes), '?')) . ')';
            $params = array_merge($params, $frontendTypes);
        } else {
            return ['', [], false];
        }

        // Profil-Scope seit Phase 6 (kein globaler Shared Pool mehr): ein Profil sieht
        // ausschliesslich seine eigenen Chunks, gezielt erweitert um die Profile aus
        // $includeProfileIds (siehe pages/profiles.php, "Wissen teilen mit Profil(en)").
        // profile_id IS NULL bleibt sichtbar - das sind KEINE Shared-Pool-Zeilen mehr,
        // sondern ausschliesslich Zeilen von profil-unabhaengigen Drittanbieter-Providern
        // (z.B. forcal, siehe ContentProviderRegistry), die es weiterhin geben kann.
        if (null !== $profile) {
            $visibleProfileIds = array_values(array_unique(array_merge([$profile->id], $profile->includeProfileIds)));
            $whereSql .= ' AND (profile_id IN (' . implode(', ', array_fill(0, count($visibleProfileIds), '?')) . ') OR profile_id IS NULL)';
            $params = array_merge($params, $visibleProfileIds);
        }

        return [$whereSql, $params, true];
    }

    /**
     * Sicherheitsnetz fuer Anfragen, bei denen die Vektorsuche an einem einzelnen, generischen
     * Substantiv vorbeitrifft (z.B. "Referenzen", "Team", "Leistungen" - ein Wort, das selbst
     * kaum Fliesstext-Aehnlichkeit zu einer EINZELNEN Unterseite hat, aber oft wortwoertlich im
     * URL-Pfad einer Kategorie steht, z.B. "/agentur/referenzen/..."). Ohne dieses Netz kann die
     * Vektorsuche fuer so eine Anfrage eine thematisch zufaellige, aber embedding-technisch
     * "naheliegende" Seite in die Top-Kandidaten heben (siehe Nutzer-Report: "Referenzen"-Anfrage
     * fand einen unabhaengigen "Weihnachtsferien"-Blogbeitrag statt echter Referenz-Unterseiten).
     *
     * Greift NUR, wenn KEIN bereits gefundener Kandidat den Suchbegriff selbst enthaelt - sonst
     * hat die Vektorsuche vermutlich schon etwas thematisch Passendes gefunden, ein zusaetzlicher
     * Volltext-Treffer wuerde dann eher verwaessern als helfen. Nutzt bewusst dieselbe
     * Sichtbarkeits-WHERE wie findSimilarContent() (buildScopeVisibilityWhere()), damit ein
     * exklusiver Inhalt eines fremden Profils hierueber nicht sichtbar werden kann.
     *
     * @param array<int, array{content: string, url: string, title: string, similarity: float, source_type: string, source_id: string}> $context
     * @return array<int, array{content: string, url: string, title: string, similarity: float, source_type: string, source_id: string}>
     */
    private function ensureKeywordMatchedContext(array $context, string $message, string $scope, ?ChatProfile $profile, int $maxContext): array
    {
        if ($scope !== 'frontend') {
            return $context;
        }

        $terms = $this->extractSearchTerms($message);
        if ($terms === []) {
            return $context;
        }

        // Bewusst KEIN frueher Ausstieg mehr, nur weil ein bereits gefundener Kandidat den
        // Suchbegriff selbst enthaelt (fruehere Fassung dieser Methode) - bei einer Anfrage wie
        // "Referenzen" reicht dafuer schon irgendeine Zufallsseite aus derselben URL-Kategorie
        // (z.B. "/agentur/referenzen/referenz/irgendwas"), was den Fallback praktisch immer
        // vorzeitig beendete, obwohl die Vektorsuche NUR diese eine schwache Seite gefunden
        // hatte. Ergaenzung/Dedupe unten uebernimmt stattdessen komplett, ob ein Kandidat schon
        // vorhanden ist (per source_type+source_id) - stellt sicher, dass zusaetzliche,
        // tatsaechlich per Stichwort gefundene Kandidaten den bereits vollen Kontext trotzdem
        // ergaenzen koennen (findSimilarContent() dedupt jetzt ausserdem per Titel, damit dafuer
        // auch wirklich Platz frei wird - siehe dortiger Kommentar).
        [$whereSql, $baseParams, $ok] = $this->buildScopeVisibilityWhere($scope, $profile);
        if (!$ok) {
            return $context;
        }

        $clauses = [];
        $params = $baseParams;
        $scoreParts = [];
        $scoreParams = [];
        foreach ($terms as $term) {
            $like = '%' . $term . '%';
            $clauses[] = '(title LIKE ? OR content LIKE ? OR url LIKE ?)';
            $params[] = $like;
            $params[] = $like;
            $params[] = $like;
            // Relevanz: Titel-Treffer zaehlen dreifach, jedes weitere Suchwort zaehlt mit
            $scoreParts[] = '(CASE WHEN title LIKE ? THEN 3 ELSE 0 END + CASE WHEN content LIKE ? OR url LIKE ? THEN 1 ELSE 0 END)';
            $scoreParams[] = $like;
            $scoreParams[] = $like;
            $scoreParams[] = $like;
        }

        // Frueher nach Datum sortiert: bei mehreren Suchwoertern kamen beliebige neue Beitraege
        // mit irgendeinem der Woerter nach vorn ("werde" → Stellenanzeigen) statt der Seite,
        // deren Titel die Frage trifft. Jetzt nach Relevanz, je Quelle der passendste Abschnitt.
        $sql = rex_sql::factory();
        $rows = $sql->getArray(
            'SELECT source_type, source_id, title, content, url, updatedate, (' . implode(' + ', $scoreParts) . ') AS kw_score
             FROM ' . rex::getTable('ai_chat_index') . '
             WHERE ' . $whereSql . ' AND (' . implode(' OR ', $clauses) . ')
             ORDER BY kw_score DESC, updatedate DESC, id DESC
             LIMIT 60',
            array_merge($scoreParams, $params),
        );
        // Nur Treffer, die die Frage wirklich abdecken: Titel-Treffer oder mindestens die Haelfte der Suchwoerter
        $minScore = max(1, (int) ceil(count($terms) / 2));
        $rows = array_values(array_filter($rows, static fn (array $r): bool => (int) $r['kw_score'] >= 3 || (int) $r['kw_score'] >= $minScore));

        $seen = [];
        $keywordItems = [];
        foreach ($rows as $row) {
            $sourceType = (string) ($row['source_type'] ?? '');
            $sourceId = (string) ($row['source_id'] ?? '');
            if ('' === $sourceType || '' === $sourceId) {
                continue;
            }

            $key = $sourceType . '|' . $sourceId;
            if (isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;

            // similarity < findProviderKeywordMatches()s 1.0: ein reiner Substring-Treffer ohne
            // jede semantische Bestaetigung ist weniger verlaesslich als ein direkter
            // Provider-Tabellen-Treffer, soll aber die Mindestschwellen in
            // hasSufficientAnswerContext()/collectDisplaySources() zuverlaessig ueberschreiten.
            $item = [
                'content' => (string) ($row['content'] ?? ''),
                'url' => (string) ($row['url'] ?? ''),
                'title' => (string) ($row['title'] ?? 'Inhalt'),
                'similarity' => 0.6,
                'source_type' => $sourceType,
                'source_id' => $sourceId,
                'updatedate' => (string) ($row['updatedate'] ?? ''),
            ];
            // wie in findSimilarContent(): Datum in den Kontext, alte Einträge abwerten
            $dated = $this->datedContextInfo($item);
            if (null !== $dated) {
                $item['content'] = 'Stand: ' . $dated['date'] . "\n" . $item['content'];
                $item['similarity'] *= $dated['factor'];
            }
            $keywordItems[] = $item;

            if (count($keywordItems) >= $maxContext) {
                break;
            }
        }

        if ($keywordItems === []) {
            return $context;
        }

        // Keyword-Treffer duerfen schwache Vektor-Kandidaten VERDRAENGEN (nicht nur freie
        // Plaetze auffuellen) - sonst haetten sie nie eine Chance, wenn $context durch
        // findSimilarContent() bereits vollstaendig (aber nur schwach relevant) gefuellt ist,
        // genau der Fall aus dem Nutzer-Report ("Referenzen" fand 3 schwache, thematisch
        // zufaellige Kandidaten OHNE freien Platz fuer einen echten Volltext-Treffer). Ein
        // bereits GUT sitzender Vektor-Treffer (similarity >= 0.6, derselbe Schwellenwert wie
        // oben fuer Keyword-Treffer) bleibt dagegen erhalten, da eine echte semantische
        // Uebereinstimmung verlaesslicher ist als ein reiner Substring-Treffer.
        // „Gut“ relativ zum besten Vektor-Treffer: absolute Werte haengen stark vom Embedding-
        // Modell ab (bei manchen liegen auch sehr passende Treffer unter 0.6 und wurden sonst
        // alle verdraengt).
        $topVector = $context !== [] ? max(array_map(static fn (array $c): float => (float) $c['similarity'], $context)) : 0.0;
        $strongThreshold = min(0.6, $topVector * 0.85);
        $strongVectorItems = array_values(array_filter($context, static fn(array $c): bool => $c['similarity'] >= $strongThreshold));

        $seenAfterStrong = [];
        foreach ($strongVectorItems as $item) {
            $seenAfterStrong[$item['source_type'] . '|' . $item['source_id']] = true;
        }

        $merged = $strongVectorItems;
        foreach ($keywordItems as $item) {
            if (count($merged) >= $maxContext) {
                break;
            }
            $key = $item['source_type'] . '|' . $item['source_id'];
            if (isset($seenAfterStrong[$key])) {
                continue;
            }
            $seenAfterStrong[$key] = true;
            $merged[] = $item;
        }

        return $merged;
    }

    private function resolveRetrievalStrategy(): RetrievalStrategyInterface
    {
        if (!VectorCapability::isSupported()) {
            return new BruteForceRetrieval();
        }

        if ($this->isHybridSearchEnabled() && $this->isFulltextIndexReady()) {
            return new HybridRrfRetrieval();
        }

        return new NativeVectorRetrieval();
    }

    private function isHybridSearchEnabled(): bool
    {
        return (bool) rex_addon::get('ai_chat')->getConfig('hybrid_search_enabled', false);
    }

    // Cached in install.php, sobald der FULLTEXT-Index (siehe HybridRrfRetrieval) erfolgreich
    // angelegt wurde - schuetzt vor einem stillen SQL-Fehler, falls ein Nutzer den Hybrid-
    // Search-Schalter auf einer Installation aktiviert, deren install.php diesen Schritt noch
    // nicht durchlaufen hat (z.B. Downgrade auf eine sehr alte Addon-Version dazwischen).
    private function isFulltextIndexReady(): bool
    {
        return (bool) rex_addon::get('ai_chat')->getConfig('fulltext_index_ready', false);
    }

    /**
     * Label -> Beschreibung (ChatProfile::$sitemapGroups[]['description']) fuer alle benannten
     * Gruppen dieses Profils - der KI als Zusatzkontext mitgegeben (siehe PromptBuilder sowie
     * die je Provider dupizierte [Bereich: ...]-Praefix-Logik in Gemini-/Cloudflare-/
     * OpenAiCompatibleService).
     *
     * @return array<string, string>
     */
    private function buildSourceLabelDescriptions(?ChatProfile $profile): array
    {
        if (null === $profile) {
            return [];
        }

        $map = [];
        foreach ($profile->sitemapGroups as $group) {
            $label = $group['label'];
            $description = $group['description'];
            if ('' !== $label && '' !== $description) {
                $map[$label] = $description;
            }
        }

        return $map;
    }

    /**
     * Menge der Labels, deren Sitemap-Gruppe als "aktuelle/zeitkritische Inhalte" markiert ist
     * (ChatProfile::$sitemapGroups[]['is_timely'], z.B. eine News-Gruppe) - genutzt fuers
     * Score-Boosting bei erkannter Aktualitaets-Anfrage (looksLikeRecencyQuery()).
     *
     * @return array<string, true>
     */
    private function buildTimelyLabelSet(?ChatProfile $profile): array
    {
        if (null === $profile) {
            return [];
        }

        $set = [];
        foreach ($profile->sitemapGroups as $group) {
            $label = $group['label'];
            if ('' !== $label && $group['is_timely']) {
                $set[$label] = true;
            }
        }

        return $set;
    }

    /**
     * Grobe Heuristik: fragt der Nutzer erkennbar nach dem aktuellen/neuesten Stand? Bewusst
     * konservativ (nur eindeutige Signalwoerter) - ein Fehlalarm hebt hoechstens den Score
     * ohnehin schon passender News-Treffer leicht an, kein hartes Ausschlusskriterium.
     */
    private function looksLikeRecencyQuery(string $message): bool
    {
        $normalized = mb_strtolower(trim($message));
        if ('' === $normalized) {
            return false;
        }

        $signalWords = [
            'aktuell', 'aktuelle', 'aktuellen', 'aktuelles', 'neueste', 'neuesten', 'neustes',
            'neuigkeiten', 'neuigkeit', 'zuletzt', 'kürzlich', 'gerade eben', 'jüngst', 'jüngste',
            'diese woche', 'diesen monat', 'heute', 'news',
        ];

        foreach ($signalWords as $word) {
            if (str_contains($normalized, $word)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<int, array{content: string, url: string, title: string, similarity: float, source_type: string, source_id: string}> $results
     * @return array<int, array{content: string, url: string, title: string, similarity: float, source_type: string, source_id: string}>
     */
    private function trimLowSignalResults(array $results, int $limit): array
    {
        if ($results === []) {
            return [];
        }

        $maxResults = max(1, $limit);
        if (count($results) <= $maxResults) {
            return $results;
        }

        $topScore = $results[0]['similarity'];
        $minSignal = max(0.12, $topScore * 0.5);
        $kept = [];

        foreach ($results as $result) {
            $score = $result['similarity'];
            if ($score < $minSignal && $kept !== []) {
                continue;
            }

            $kept[] = $result;
            if (count($kept) >= $maxResults) {
                break;
            }
        }

        // Die Schleife haengt beim ersten Durchlauf immer ein Element an (der $kept !== []-Check
        // greift erst ab der zweiten Iteration), $kept ist danach also garantiert nicht leer.
        return $kept;
    }

    private function isRerankEnabled(): bool
    {
        return (bool) rex_addon::get('ai_chat')->getConfig('rerank_enabled', true);
    }

    private function getRerankCandidateCount(): int
    {
        $configured = (int) rex_addon::get('ai_chat')->getConfig('rerank_candidate_count', 20);

        return $configured > 0 ? $configured : 20;
    }

    /**
     * Reines Heuristik-Re-Ranking ohne zusaetzlichen KI-Aufruf: die reine Cosine-Similarity
     * kennt den tatsaechlichen Wortlaut der Frage nicht und kann dadurch thematisch zufaellige,
     * aber embedding-technisch naheliegende Kandidaten ueber tatsaechlich passendere stellen
     * (dieselbe Grundursache wie bei den Domainname-/Stichwort-Problemen, die
     * collectDisplaySources()/getGermanStopwords() bereits an anderer Stelle beheben). Score
     * ist eine gewichtete Mischung aus normalisierter Similarity (Hauptsignal, 70%) und
     * Keyword-Ueberdeckung mit der Anfrage (Korrektiv, 30%) - kein Ersatz fuer ein echtes
     * Modell-basiertes Re-Ranking, aber ohne zusaetzliche Latenz/Kosten umsetzbar. Gibt die
     * Kandidaten unveraendert (nur neu sortiert) zurueck, ihre Original-Arrays bleiben
     * unangetastet.
     *
     * @param array<int, array{content: string, url: string, title: string, similarity: float, source_type: string, source_id: string}> $results
     * @return array<int, array{content: string, url: string, title: string, similarity: float, source_type: string, source_id: string}>
     */
    private function rerankResults(array $results, string $message): array
    {
        $tokens = $this->extractRelevantTokens($message);
        if ($tokens === [] || count($results) <= 1) {
            return $results;
        }

        $maxSimilarity = 0.0;
        foreach ($results as $result) {
            $maxSimilarity = max($maxSimilarity, (float) $result['similarity']);
        }
        if ($maxSimilarity <= 0.0) {
            $maxSimilarity = 1.0;
        }

        $tokenCount = count($tokens);
        $scored = [];
        foreach ($results as $index => $result) {
            $text = strtolower($result['title'] . ' ' . $this->stripIndexMetadataPrefix($result['content']) . ' ' . $this->stripUrlHost($result['url']));
            $matches = 0;
            foreach ($tokens as $token) {
                if ($this->tokenMatchesText($text, $token)) {
                    ++$matches;
                }
            }

            $overlapScore = $matches / $tokenCount;
            $normalizedSimilarity = (float) $result['similarity'] / $maxSimilarity;
            $scored[] = ['index' => $index, 'score' => 0.7 * $normalizedSimilarity + 0.3 * $overlapScore];
        }

        usort($scored, static fn (array $a, array $b): int => $b['score'] <=> $a['score']);

        $reordered = [];
        foreach ($scored as $entry) {
            $reordered[] = $results[$entry['index']];
        }

        return $reordered;
    }

    /**
     * @param array<int, array{content: string, url: string, title: string, similarity: float, source_type: string, source_id: string}> $context
     */
    private function hasSufficientAnswerContext(array $context, string $message): bool
    {
        if ($context === []) {
            return false;
        }

        $topSimilarity = (float) ($context[0]['similarity'] ?? 0.0);
        if ($topSimilarity >= 0.42) {
            return true;
        }

        $tokens = $this->extractRelevantTokens($message);
        if ($tokens === []) {
            return $topSimilarity >= 0.30;
        }

        $bestCoverage = 0.0;
        foreach ($context as $item) {
            $text = mb_strtolower(trim($item['title'] . ' ' . $item['content'] . ' ' . $item['url']));
            if ($text === '') {
                continue;
            }

            $matchedTokens = 0;
            foreach ($tokens as $token) {
                if ($token !== '' && $this->tokenMatchesText($text, $token)) {
                    $matchedTokens++;
                }
            }

            $coverage = $matchedTokens / count($tokens);
            if ($coverage > $bestCoverage) {
                $bestCoverage = $coverage;
            }
        }

        if ($bestCoverage >= 0.75 && $topSimilarity >= 0.20) {
            return true;
        }

        if ($bestCoverage >= 0.50 && $topSimilarity >= 0.28) {
            return true;
        }

        return false;
    }

    private function buildInsufficientContextAnswer(): string
    {
        return 'Dazu habe ich in den aktuell indizierten Inhalten keine verlässlichen Informationen. Ich möchte hier nichts erfinden. Bitte formuliere die Frage genauer oder ergänze die Information im Index.';
    }

    /**
     * @return list<string>
     */
    private function getEnabledFrontendProviderSourceTypes(): array
    {
        $registry = new ContentProviderRegistry();
        $providers = $registry->getEnabledProviders(rex_addon::get('ai_chat'));

        $types = [];
        foreach ($providers as $provider) {
            foreach ($provider->getSupportedSourceTypes() as $sourceType) {
                $sourceType = trim((string) $sourceType);
                if ($sourceType === '') {
                    continue;
                }

                $types[] = $sourceType;
            }
        }

        /** @var list<string> $unique */
        $unique = array_values(array_unique($types));

        return $unique;
    }

    /**
     * Ein Profil kann YForm-Tabellen und/oder Medienpool-PDFs exklusiv fuer sich indexieren
     * (ChatProfile::$yformProfileIds/$pdfMediaIds/$pdfCategoryIds), unabhaengig davon, ob der
     * jeweilige Content-Provider auch global fuer den Shared Pool aktiviert ist
     * (getEnabledFrontendProviderSourceTypes() liest nur diese globale Einstellung). Ohne diese
     * Ergaenzung waeren exklusiv indexierte Inhalte fuer die Live-Suche (search()) unsichtbar -
     * source_type IN (...) wuerde sie aus dem WHERE herausfiltern, obwohl sie erfolgreich
     * indexiert wurden und ueber den Chat/RAG-Pfad (ohne diese Einschraenkung) bereits gefunden
     * werden.
     *
     * @return list<string>
     */
    private function getProfileExclusiveSourceTypes(?ChatProfile $profile): array
    {
        if (null === $profile) {
            return [];
        }

        $types = [];
        foreach ($profile->yformProfileIds as $yformProfileId) {
            $types[] = YformProfiles::sourceTypeForProfile($yformProfileId);
        }
        if ([] !== $profile->pdfMediaIds || [] !== $profile->pdfCategoryIds) {
            $types[] = 'mediapool_pdf';
        }

        return $types;
    }

    /**
     * @param array<int, array{content: string, url: string, title: string, similarity: float, source_type: string, source_id: string}> $context
     * @return array<int, array{content: string, url: string, title: string, similarity: float, source_type: string, source_id: string}>
     */
    private function ensureForcalContextForIntent(array $context, string $message, string $scope, int $maxContext): array
    {
        if ($scope !== 'frontend' || !$this->isForcalHybridEnabled()) {
            return $context;
        }

        if (!$this->hasForcalIntent($message)) {
            return $context;
        }

        foreach ($context as $item) {
            if ($item['source_type'] === 'forcal_entry') {
                return $context;
            }
        }

        $keywordMatches = $this->findForcalKeywordMatches($message, 2);
        if ($keywordMatches === []) {
            return $context;
        }

        $seen = [];
        $merged = [];

        foreach ($keywordMatches as $item) {
            $key = $item['source_type'] . '|' . $item['source_id'];
            if (isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            $merged[] = $item;
        }

        foreach ($context as $item) {
            $key = $item['source_type'] . '|' . $item['source_id'];
            if (isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            $merged[] = $item;
        }

        $maxContext = max(1, $maxContext);

        return array_slice($merged, 0, $maxContext);
    }

    private function hasForcalIntent(string $message): bool
    {
        $query = mb_strtolower(trim($message));
        if ($query === '') {
            return false;
        }

        foreach ($this->getForcalIntentKeywords() as $keyword) {
            $needle = mb_strtolower(trim($keyword));
            if ($needle === '') {
                continue;
            }

            if (preg_match('/\s/u', $needle) === 1) {
                if (str_contains($query, $needle)) {
                    return true;
                }
                continue;
            }

            if (preg_match('/\b' . preg_quote($needle, '/') . '\b/u', $query) === 1) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return list<string>
     */
    private function getForcalIntentKeywords(): array
    {
        $configured = rex_addon::get('ai_chat')->getConfig('forcal_intent_keywords', '');

        $raw = '';
        if (is_array($configured)) {
            $raw = implode("\n", array_map(static fn($item): string => is_string($item) ? $item : '', $configured));
        } elseif (is_string($configured)) {
            $raw = $configured;
        }

        $parts = preg_split('/[\r\n,;]+/', $raw);
        $keywords = [];
        if (is_array($parts)) {
            foreach ($parts as $part) {
                $keyword = trim((string) $part);
                if ($keyword !== '') {
                    $keywords[] = $keyword;
                }
            }
        }

        if ($keywords === []) {
            $keywords = ['termin', 'termine', 'kalender', 'event', 'veranstaltung', 'demnächst', 'nächste', 'letzte', 'zuletzt', 'vergangen'];
        }

        /** @var list<string> $unique */
        $unique = array_values(array_unique($keywords));

        return $unique;
    }

    /**
     * @return array<int, array{content: string, url: string, title: string, similarity: float, source_type: string, source_id: string}>
     */
    private function findForcalKeywordMatches(string $message, int $limit = 2): array
    {
        $terms = $this->extractSearchTerms($message);
        if ($terms === []) {
            $needle = trim($message);
            if ($needle !== '') {
                $terms = [$needle];
            }
        }

        if ($terms === []) {
            return [];
        }

        $sql = rex_sql::factory();
        $table = rex::getTable('ai_chat_index');

        $clauses = [];
        $params = [];
        foreach ($terms as $term) {
            $like = '%' . $term . '%';
            $clauses[] = '(title LIKE ? OR content LIKE ?)';
            $params[] = $like;
            $params[] = $like;
        }

        $where = implode(' OR ', $clauses);
        $rows = $sql->getArray(
            'SELECT source_type, source_id, title, content, url, updatedate
             FROM ' . $table . '
             WHERE source_type = ? AND (' . $where . ')
             ORDER BY updatedate DESC, id DESC
             LIMIT 20',
            array_merge(['forcal_entry'], $params),
        );

        $matches = [];
        $seen = [];
        foreach ($rows as $row) {
            $sourceType = (string) ($row['source_type'] ?? '');
            $sourceId = (string) ($row['source_id'] ?? '');
            if ($sourceType === '' || $sourceId === '') {
                continue;
            }

            $key = $sourceType . '|' . $sourceId;
            if (isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;

            $content = (string) ($row['content'] ?? '');
            $nextSummary = $this->getForcalNextOccurrenceSummaryBySourceId($sourceId, $this->hasForcalPastIntent($message));
            if ($nextSummary !== '') {
                $content = trim($content . "\n\n" . $nextSummary);
            }

            $matches[] = [
                'content' => $content,
                'url' => (string) ($row['url'] ?? ''),
                'title' => (string) ($row['title'] ?? 'forcal Termin'),
                'similarity' => 1.0,
                'source_type' => $sourceType,
                'source_id' => $sourceId,
            ];

            if (count($matches) >= $limit) {
                break;
            }
        }

        return $matches;
    }

    /**
     * @param array<int, array{content: string, url: string, title: string, similarity: float, source_type: string, source_id: string}> $context
     * @return array<int, array{content: string, url: string, title: string, similarity: float, source_type: string, source_id: string}>
     */
    private function ensureProviderContextByKeyword(array $context, string $message, string $scope, int $maxContext): array
    {
        if ($scope !== 'frontend') {
            return $context;
        }

        $providerSourceTypes = array_values(array_filter(
            $this->getEnabledFrontendProviderSourceTypes(),
            static fn (string $type): bool => $type !== 'forcal_entry',
        ));

        if ($providerSourceTypes === []) {
            return $context;
        }

        foreach ($context as $item) {
            if (in_array($item['source_type'], $providerSourceTypes, true)) {
                return $context;
            }
        }

        // Provider-Einträge (z. B. Ansprechpersonen) per Stichwort nur ergänzen, wenn nach einer Person gefragt
        // wird oder ein Name fällt. Früher genügte ein Wort irgendwo im Eintrag („Schiedsrichter“, „2013“), und
        // zwei beliebige Einträge verdrängten mit Ähnlichkeit 1.0 die eigentlich passenden Inhalte.
        $personIntent = $this->looksLikePersonQuery($message);
        $keywordMatches = $this->findProviderKeywordMatches($message, $providerSourceTypes, 2, $personIntent);
        if ($keywordMatches === []) {
            return $context;
        }

        $maxContext = max(1, $maxContext);
        $topSimilarity = $context !== [] ? max(array_map(static fn (array $c): float => (float) $c['similarity'], $context)) : 0.6;
        $strongThreshold = $topSimilarity * 0.85;

        $seen = [];
        $strong = [];
        $weak = [];
        foreach ($context as $item) {
            $seen[$item['source_type'] . '|' . $item['source_id']] = true;
            if ((float) $item['similarity'] >= $strongThreshold) {
                $strong[] = $item;
            } else {
                $weak[] = $item;
            }
        }

        // Stichwort-Treffer verdrängen nur schwache Kandidaten, nie gut passende
        $merged = $strong;
        foreach ($keywordMatches as $item) {
            if (count($merged) >= $maxContext) {
                break;
            }
            $key = $item['source_type'] . '|' . $item['source_id'];
            if (isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            $item['similarity'] = min((float) $item['similarity'], max(0.5, $topSimilarity * 0.9));
            $merged[] = $item;
        }
        foreach ($weak as $item) {
            if (count($merged) >= $maxContext) {
                break;
            }
            $merged[] = $item;
        }

        return $merged;
    }

    /**
     * Markiert vergangene Termine im Kontext mit „(vorbei)“. Kleinere Modelle vergleichen Daten nicht
     * zuverlässig mit dem heutigen Datum und nannten z. B. Lehrgänge vom September als „die nächsten“.
     * Stichtage wie „Stand: …“ bleiben unmarkiert.
     *
     * @param array<int, array<string, mixed>> $context
     * @return array<int, array<string, mixed>>
     */
    private function markPastDates(array $context, ?int $now = null): array
    {
        $today = mktime(0, 0, 0, (int) date('n', $now ?? time()), (int) date('j', $now ?? time()), (int) date('Y', $now ?? time()));
        $months = ['januar' => 1, 'jan' => 1, 'februar' => 2, 'feb' => 2, 'märz' => 3, 'maerz' => 3, 'april' => 4, 'apr' => 4, 'mai' => 5, 'juni' => 6, 'juli' => 7, 'august' => 8, 'aug' => 8, 'september' => 9, 'sept' => 9, 'sep' => 9, 'oktober' => 10, 'okt' => 10, 'november' => 11, 'nov' => 11, 'dezember' => 12, 'dez' => 12];
        $monthPattern = implode('|', array_map(static fn (string $m): string => preg_quote($m, '/'), array_keys($months)));
        $pattern = '/(?<!Stand: )(?<!Stand:)\b(?:(\d{1,2})\.(\d{1,2})\.(20\d{2})|(\d{1,2})\.\s*(' . $monthPattern . ')\.?\s+(20\d{2}))(?!\d)(?!\s*\(vorbei\))/iu';

        // „12. bis 26. September“ ohne Jahr: Jahr aus dem Stand-Datum des Abschnitts (Meldungen)
        $noYearPattern = '/\b(\d{1,2})\.\s*(' . $monthPattern . ')\b\.?(?!\s*\d)(?!\s*\(vorbei\))/iu';

        foreach ($context as $i => $item) {
            $content = (string) ($item['content'] ?? '');
            if ('' === $content) {
                continue;
            }
            if (1 === preg_match('/^Stand: (\d{2})\.(\d{2})\.(\d{4})/', $content, $stand)) {
                $standTs = (int) mktime(0, 0, 0, (int) $stand[2], (int) $stand[1], (int) $stand[3]);
                $marked = preg_replace_callback($noYearPattern, static function (array $m) use ($months, $today, $standTs, $stand): string {
                    $month = $months[mb_strtolower($m[2])] ?? 0;
                    $year = (int) $stand[3];
                    $ts = (int) mktime(0, 0, 0, $month, (int) $m[1], $year);
                    // deutlich vor der Meldung: gemeint ist das Folgejahr
                    if ($ts < $standTs - 60 * 86400) {
                        $ts = (int) mktime(0, 0, 0, $month, (int) $m[1], $year + 1);
                    }

                    return $month > 0 && $ts < $today ? $m[0] . ' (vorbei)' : $m[0];
                }, $content);
                $content = is_string($marked) ? $marked : $content;
            }
            $marked = preg_replace_callback($pattern, static function (array $m) use ($months, $today): string {
                if ('' !== ($m[1] ?? '')) {
                    $ts = mktime(0, 0, 0, (int) $m[2], (int) $m[1], (int) $m[3]);
                } else {
                    $ts = mktime(0, 0, 0, $months[mb_strtolower($m[5])] ?? 0, (int) $m[4], (int) $m[6]);
                }

                return false !== $ts && $ts < $today ? $m[0] . ' (vorbei)' : $m[0];
            }, $content);
            if (is_string($marked)) {
                $context[$i]['content'] = $marked;
            }
        }

        return $context;
    }

    /**
     * Entfernt Web-Adressen aus der Antwort, die weder im Kontext noch im Trigger-Inhalt vorkommen. Modelle
     * erfinden sonst plausibel aussehende Adressen („/werde-schiedsrichter/“), die ins Leere führen.
     * Markdown-Links behalten ihren Text, nackte Adressen werden entfernt.
     *
     * @param array<int, array<string, mixed>> $context
     */
    private function removeUnverifiedLinks(string $answer, array $context, string $extra = ''): string
    {
        $known = mb_strtolower($extra);
        foreach ($context as $item) {
            $known .= "\n" . mb_strtolower((string) ($item['content'] ?? '')) . "\n" . mb_strtolower((string) ($item['url'] ?? ''));
        }
        $normalize = static function (string $url): string {
            $url = mb_strtolower(trim($url));
            $url = (string) preg_replace('~^(https?://)?(www\.)?~', '', $url);

            return rtrim($url, '/.');
        };
        $knownNormalized = (string) preg_replace('~(https?://)?(www\.)?~', '', $known);
        $isKnown = static function (string $url) use ($normalize, $knownNormalized): bool {
            if (str_starts_with($url, 'mailto:') || str_starts_with($url, 'tel:') || str_starts_with($url, '#')) {
                return true;
            }
            $n = $normalize($url);
            if ('' === $n) {
                return true;
            }
            // relative Pfade und volle Adressen: muss im Kontext stehen
            return str_contains($knownNormalized, $n) || str_contains($knownNormalized, ltrim($n, '/'));
        };

        // [Text](url)
        $answer = (string) preg_replace_callback('/\[([^\]\n]+)\]\(([^)\s]+)\)/u', static function (array $m) use ($isKnown): string {
            return $isKnown($m[2]) ? $m[0] : $m[1];
        }, $answer);

        // nackte Adressen (nicht innerhalb eines verbliebenen Markdown-Links)
        $answer = (string) preg_replace_callback('~(?<![(\[/\w])(?:https?://|www\.)[^\s)<>\]]+~iu', static function (array $m) use ($isKnown): string {
            $url = rtrim($m[0], '.,;:!?');
            $tail = substr($m[0], strlen($url));

            return $isKnown($url) ? $m[0] : $tail;
        }, $answer);

        return (string) preg_replace('/[ \t]+([.,;:!?])/u', '$1', $answer);
    }

    /**
     * Weniger als 40 Buchstaben ohne Web-Adressen.
     */
    private static function isNearlyEmptyContent(string $content): bool
    {
        $text = (string) preg_replace('~(https?://|www\.)\S+~iu', '', $content);
        $letters = (string) preg_replace('/[^\p{L}]/u', '', $text);

        return mb_strlen($letters) < 40;
    }

    /**
     * Fragt die Nachricht nach einer Person bzw. Anlaufstelle?
     */
    private function looksLikePersonQuery(string $message): bool
    {
        return 1 === preg_match('/\b(wer|wem|wen|ansprech\w*|kontakt\w*|zuständig\w*|zustaendig\w*|verantwortlich\w*|erreich\w*|telefon\w*|nummer|e-?mail\w*|mail|adresse|vorsitz\w*|leiter\w*|leitung|beauftragt\w*|referent\w*|geschäftsführ\w*|staffelleit\w*|obmann|obfrau)\b/iu', $message);
    }

    /**
     * @param list<string> $sourceTypes
     * @return array<int, array{content: string, url: string, title: string, similarity: float, source_type: string, source_id: string}>
     */
    private function findProviderKeywordMatches(string $message, array $sourceTypes, int $limit = 2, bool $personIntent = true): array
    {
        if ($sourceTypes === []) {
            return [];
        }

        $terms = $this->extractSearchTerms($message);
        if ($terms === []) {
            $needle = trim($message);
            if ($needle !== '') {
                $terms = [$needle];
            }
        }

        if ($terms === []) {
            return [];
        }

        $sql = rex_sql::factory();
        $table = rex::getTable('ai_chat_index');

        $typePlaceholders = implode(', ', array_fill(0, count($sourceTypes), '?'));
        $clauses = [];
        $params = $sourceTypes;

        // Fragewörter („zuständig“, „Ansprechpartner“ …) sind kein Thema und treffen sonst beliebige Funktionen
        $terms = array_values(array_filter($terms, fn (string $term): bool => !$this->looksLikePersonQuery($term)));
        if ($terms === []) {
            return [];
        }

        // Nur Titel-Treffer (Name und Funktion), sortiert nach Anzahl getroffener Suchwörter. Ohne erkennbare
        // Frage nach einer Person muss ein Suchwort im Namen stehen (Teil vor „–“), nicht nur in der Funktion.
        $scoreParts = [];
        $scoreParams = [];
        foreach ($terms as $term) {
            $like = '%' . $term . '%';
            $clauses[] = 'title LIKE ?';
            $params[] = $like;
            $scoreParts[] = '(CASE WHEN title LIKE ? THEN 1 ELSE 0 END)';
            $scoreParams[] = $like;
        }

        $where = implode(' OR ', $clauses);
        $rows = $sql->getArray(
            'SELECT source_type, source_id, title, content, url, updatedate, (' . implode(' + ', $scoreParts) . ') AS kw_score
             FROM ' . $table . '
             WHERE source_type IN (' . $typePlaceholders . ') AND (' . $where . ')
             ORDER BY kw_score DESC, updatedate DESC, id DESC
             LIMIT 20',
            array_merge($scoreParams, $params),
        );
        if (!$personIntent) {
            $rows = array_values(array_filter($rows, static function (array $row) use ($terms): bool {
                $name = mb_strtolower(trim((string) preg_split('/\s+[–-]\s+/u', (string) ($row['title'] ?? ''), 2)[0]));
                foreach ($terms as $term) {
                    if (mb_strlen($term) >= 3 && str_contains($name, mb_strtolower($term))) {
                        return true;
                    }
                }
                return false;
            }));
        }

        $matches = [];
        $seen = [];
        foreach ($rows as $row) {
            $sourceType = (string) ($row['source_type'] ?? '');
            $sourceId = (string) ($row['source_id'] ?? '');
            if ($sourceType === '' || $sourceId === '') {
                continue;
            }

            $key = $sourceType . '|' . $sourceId;
            if (isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;

            $match = [
                'content' => (string) ($row['content'] ?? ''),
                'url' => (string) ($row['url'] ?? ''),
                'title' => (string) ($row['title'] ?? 'Inhalt'),
                'similarity' => 1.0,
                'source_type' => $sourceType,
                'source_id' => $sourceId,
                'updatedate' => (string) ($row['updatedate'] ?? ''),
            ];
            // Datierte Treffer: Datum in den Kontext, alte abwerten (wie findSimilarContent())
            $dated = $this->datedContextInfo($match);
            if (null !== $dated) {
                $match['content'] = 'Stand: ' . $dated['date'] . "\n" . $match['content'];
                $match['similarity'] *= $dated['factor'];
            }
            $matches[] = $match;

            if (count($matches) >= $limit) {
                break;
            }
        }

        return $matches;
    }

    /**
     * Duenne Wrapper um VectorMath - bleiben hier fuer den FAQ-Cache-Treffer-Abgleich
     * (findCachedAnswer()), der unabhaengig von der gewaehlten Retrieval-Strategie immer
     * brute-force bleibt (siehe TODO.md). Retrieval selbst (findSimilarContent()) nutzt
     * VectorMath direkt ueber BruteForceRetrieval/NativeVectorRetrieval.
     *
     * @param float[] $vector
     */
    private function vectorMagnitude(array $vector): float
    {
        return VectorMath::magnitude($vector);
    }

    /**
     * @param float[] $vec1
     * @param float[] $vec2
     */
    private function cosineSimilarity(array $vec1, array $vec2, float $magnitude1, ?float $magnitude2 = null): float
    {
        return VectorMath::cosineSimilarity($vec1, $vec2, $magnitude1, $magnitude2);
    }

    /**
     * @param float[] $userEmbedding
     */
    private function findCachedAnswer(array $userEmbedding, string $scope, int $profileId, ?string $currentQuestion = null): ?string
    {
        $normalizedCurrentQuestion = $this->normalizeQuestionForCache((string) ($currentQuestion ?? ''));
        $sql = rex_sql::factory();

        if ($currentQuestion !== null && $currentQuestion !== '') {
            $exactMatch = $sql->getArray(
                'SELECT answer FROM ' . rex::getTable('ai_chat_cache') . ' WHERE scope = ? AND profile_id = ? AND question = ? AND created_at >= ? ORDER BY id DESC LIMIT 1',
                [$scope, $profileId, $currentQuestion, $this->cacheValidSince()],
            );
            if ($exactMatch !== []) {
                return (string) ($exactMatch[0]['answer'] ?? '');
            }
        }

        $candidateLimit = $this->getCacheCandidateLimit();
        $queryMagnitude = $this->vectorMagnitude($userEmbedding);
        $sql->setQuery(
            'SELECT question, answer, embedding, embedding_norm FROM ' . rex::getTable('ai_chat_cache') . ' WHERE scope = ? AND profile_id = ? AND created_at >= ? ORDER BY created_at DESC, id DESC LIMIT ' . $candidateLimit,
            [$scope, $profileId, $this->cacheValidSince()],
        );

        foreach ($sql as $row) {
            $cachedQuestion = (string) $row->getValue('question');
            if ($normalizedCurrentQuestion !== '' && $this->questionsAreEquivalentForCache((string) ($currentQuestion ?? ''), $cachedQuestion, $normalizedCurrentQuestion)) {
                return (string) $row->getValue('answer');
            }

            /** @var mixed $decoded */
            $decoded = json_decode((string) $row->getValue('embedding'), true);
            if (!is_array($decoded)) {
                continue;
            }

            $storedMagnitude = $row->getValue('embedding_norm');
            $similarity = $this->cosineSimilarity(
                $userEmbedding,
                $decoded,
                $queryMagnitude,
                is_numeric($storedMagnitude) ? (float) $storedMagnitude : null,
            );
            $threshold = (float) rex_addon::get('ai_chat')->getConfig('cache_similarity', 0.95);
            if ($similarity >= $threshold) {
                return (string) $row->getValue('answer');
            }
        }

        return null;
    }

    /**
     * @param float[] $embedding
     */
    private function cacheAnswer(string $question, array $embedding, string $answer, string $scope, int $profileId): void
    {
        // Abgelaufene Einträge entfernen (Antworten enthalten Termine und Zuständigkeiten, die veralten)
        rex_sql::factory()->setQuery('DELETE FROM ' . rex::getTable('ai_chat_cache') . ' WHERE created_at < ?', [$this->cacheValidSince()]);

        $normalizedQuestion = $this->normalizeQuestionForCache($question);
        if ($normalizedQuestion !== '') {
            $sql = rex_sql::factory();
            $existing = $sql->getArray(
                'SELECT question FROM ' . rex::getTable('ai_chat_cache') . ' WHERE scope = :scope AND profile_id = :profile_id ORDER BY created_at DESC, id DESC LIMIT ' . $this->getCacheCandidateLimit(),
                ['scope' => $scope, 'profile_id' => $profileId],
            );

            foreach ($existing as $row) {
                $cachedQuestion = (string) ($row['question'] ?? '');
                if ($cachedQuestion === '') {
                    continue;
                }

                if ($this->questionsAreEquivalentForCache($question, $cachedQuestion, $normalizedQuestion)) {
                    return;
                }
            }
        }

        $sql = rex_sql::factory();
        $sql->setTable(rex::getTable('ai_chat_cache'));
        $sql->setValue('question', $question);
        $sql->setValue('embedding', json_encode($embedding));
        $sql->setValue('embedding_norm', $this->vectorMagnitude($embedding));
        $sql->setValue('answer', $answer);
        $sql->setValue('scope', $scope);
        $sql->setValue('profile_id', $profileId);
        $sql->setValue('created_at', date('Y-m-d H:i:s'));
        $sql->insert();
    }

    /**
     * Gültigkeit gecachter Antworten (Einstellung cache_ttl_days, Standard 14 Tage).
     */
    private function cacheValidSince(): string
    {
        $days = max(1, (int) rex_addon::get('ai_chat')->getConfig('cache_ttl_days', 14));

        return date('Y-m-d H:i:s', time() - $days * 86400);
    }

    /**
     * Nur vollständige, zeitunabhängige Fragen cachen: Ein einzelnes Stichwort („wsv“, „8er“) ist mehrdeutig,
     * und Fragen nach „heute“, „nächste“, „aktuell“ … hängen vom Datum ab.
     */
    private function isCacheableQuestion(string $question): bool
    {
        $words = preg_split('/\s+/u', trim($question), -1, PREG_SPLIT_NO_EMPTY);
        if (!is_array($words) || count($words) < 3) {
            return false;
        }

        return 1 !== preg_match('/\b(heute|morgen|gestern|jetzt|gerade|aktuell\w*|derzeit|momentan|nächste\w*|naechste\w*|kommende\w*|demnächst|bald|diese[nrms]? (woche|wochenende|monat|jahr|saison)|wochenende|offen|geöffnet|geoeffnet|erreichbar|neueste\w*|letzte\w*|wann)\b/iu', $question);
    }

    private function normalizeQuestionForCache(string $question): string
    {
        $normalized = mb_strtolower(trim($question));
        $normalized = preg_replace('/&nbsp;|\s+/u', ' ', $normalized);
        $normalized = preg_replace('/[^\p{L}\p{N}\s]/u', ' ', (string) $normalized);
        $normalized = preg_replace('/\s+/u', ' ', trim((string) $normalized));

        return (string) $normalized;
    }

    private function questionsAreEquivalentForCache(string $questionA, string $questionB, ?string $normalizedQuestionA = null): bool
    {
        $normalizedA = $normalizedQuestionA ?? $this->normalizeQuestionForCache($questionA);
        $normalizedB = $this->normalizeQuestionForCache($questionB);

        if ($normalizedA === '' || $normalizedB === '') {
            return false;
        }

        if ($normalizedA === $normalizedB) {
            return true;
        }

        $tokensA = preg_split('/\s+/u', $normalizedA, -1, PREG_SPLIT_NO_EMPTY);
        $tokensB = preg_split('/\s+/u', $normalizedB, -1, PREG_SPLIT_NO_EMPTY);

        if (!is_array($tokensA) || !is_array($tokensB)) {
            return false;
        }

        $tokenSetA = array_values(array_unique($tokensA));
        $tokenSetB = array_values(array_unique($tokensB));
        $intersection = array_intersect($tokenSetA, $tokenSetB);
        // $tokenSetA ist nie leer (preg_split(...PREG_SPLIT_NO_EMPTY) liefert hier immer eine
        // non-empty-list), array_merge/array_unique koennen $union also nie auf [] reduzieren.
        $union = array_values(array_unique(array_merge($tokenSetA, $tokenSetB)));

        $similarity = count($intersection) / count($union);

        return $similarity >= 0.7;
    }

    private function parseMarkdown(string $markdown): string
    {
        $markdown = $this->normalizeEscapedLineBreaks($markdown);
        $markdown = $this->linkifyEmailAddresses($markdown);
        $parsedown = new \Parsedown();
        $parsedown->setSafeMode(true);
        $html = (string) $parsedown->text($markdown);
        $sourcesTitle = (string) rex_addon::get('ai_chat')->getConfig('sources_title', 'Links:');
        $html = str_replace('<p><strong>' . rex_escape($sourcesTitle) . ':</strong></p>', '<hr><p><strong>' . rex_escape($sourcesTitle) . ':</strong></p>', $html);

        return str_replace('<a href="', '<a target="_blank" rel="noopener noreferrer" href="', $html);
    }

    private function linkifyEmailAddresses(string $text): string
    {
        return (string) preg_replace_callback(
            '/(?<![\w@.\/-])([a-z0-9.!#$%&\'*+\/=?^_`{|}~-]+@[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?(?:\.[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?)+)/i',
            static fn(array $match): string => '[' . $match[1] . '](mailto:' . $match[1] . ')',
            $text
        );
    }

    private function normalizeAnswerMarkdown(string $answer): string
    {
        // Einige Provider liefern escaped Newlines ("\\n") statt echter Umbrüche.
        // Für sauberes Markdown/Parsedown hier in echte Zeilenumbrüche wandeln.
        $answer = $this->normalizeEscapedLineBreaks($answer);
        $answer = $this->normalizeUtf8Text($answer);

        // Prevent Parsedown from interpreting date-like bullets (e.g. "- 01. August")
        // as nested ordered lists with empty bullet wrappers.
        $dateBulletFixed = preg_replace('/^(\s*[-*]\s+)(\d{1,2})\.(\s+)/m', '$1$2\\.$3', $answer);
        if (is_string($dateBulletFixed)) {
            $answer = $dateBulletFixed;
        }

        // Defense-in-depth zusaetzlich zur Prompt-Anweisung (PromptBuilder::markdownFormattingInstruction()):
        // LLMs trennen Listen von vorangehendem Fliesstext oft nur mit einem einzelnen
        // Zeilenumbruch statt einer Leerzeile - nach CommonMark/Parsedown ist das eine reine
        // Fortsetzung desselben Absatzes ("lazy continuation"), die Liste wird dann nie als
        // <ol>/<ul> erkannt, sondern zu Fliesstext mit sichtbaren "1." / "-" verschmolzen. Vor
        // jeder Listenzeile, die nicht schon durch eine Leerzeile abgetrennt ist, eine Leerzeile
        // einfuegen - trifft auch aufeinanderfolgende Listenpunkte (harmlos, ergibt hoechstens
        // eine "loose list" mit etwas mehr Absatz je Punkt statt eines Formatierungsfehlers).
        $listBlockFixed = preg_replace('/(?<=\S)\n([ \t]{0,3}(?:\d{1,3}\.|[-*])\s)/', "\n\n$1", $answer);
        if (is_string($listBlockFixed)) {
            $answer = $listBlockFixed;
        }

        $sourcesTitle = (string) rex_addon::get('ai_chat')->getConfig('sources_title', 'Links:');
        $titlePattern = preg_quote($sourcesTitle, '/');

        // Keep sources heading out of previous list/paragraph flow.
        // Ersetzung in doppelten Anfuehrungszeichen: '$1\n\n$2' fuegte ein woertliches "\n" ein,
        // das als sichtbares „\n\n“ vor „Links:“ in jeder Antwort landete.
        $inlineSourcesFixed = preg_replace('/([^\n])[ \t]+(\*\*' . $titlePattern . '\*\*)/u', "\$1\n\n\$2", $answer);
        if (is_string($inlineSourcesFixed)) {
            $answer = $inlineSourcesFixed;
        }

        $singleBreakSourcesFixed = preg_replace('/([^\n])\n(\*\*' . $titlePattern . '\*\*)/u', "\$1\n\n\$2", $answer);
        if (is_string($singleBreakSourcesFixed)) {
            $answer = $singleBreakSourcesFixed;
        }

        $sourceSeparatorFixed = preg_replace('/\n{2}(\*\*' . $titlePattern . '\*\*)/u', "\n\n---\n\n$1", $answer, 1);
        if (is_string($sourceSeparatorFixed)) {
            $answer = $sourceSeparatorFixed;
        }

        return $answer;
    }

    private function normalizeEscapedLineBreaks(string $text): string
    {
        $text = str_replace(["\\r\\n", "\\n", "\\r"], ["\n", "\n", "\n"], $text);

        $patterns = [
            '/\\\\r\\\\n/u' => "\n",
            '/\\\\n/u' => "\n",
            '/\\\\r/u' => "\n",
            '/\\\\+n/u' => "\n",
            '/\\\\+r/u' => "\n",
        ];

        foreach ($patterns as $pattern => $replacement) {
            $normalized = preg_replace($pattern, $replacement, $text);
            if (is_string($normalized)) {
                $text = $normalized;
            }
        }

        return $text;
    }

    private function removeSourcesSection(string $answer): string
    {
        $answer = $this->normalizeUtf8Text($answer);

        $sourcesTitle = (string) rex_addon::get('ai_chat')->getConfig('sources_title', 'Links:');
        $titlePattern = preg_quote($sourcesTitle, '/');

        $pattern = '/\n{2}\*\*' . $titlePattern . '\*\*\n(?:- \[[^\]]+\]\([^\)]+\)\n?)+$/';
        $stripped = preg_replace($pattern, '', $answer);

        if (is_string($stripped)) {
            $answer = $stripped;
        }

        // Safety net: remove trailing markdown citation blocks even if title differs.
        $fallbackPattern = '/\n{2}(?:\*\*[^\n]+\*\*\n)?(?:- \[[^\]]+\]\([^\)]+\)\n?){2,}$/';
        $strippedFallback = preg_replace($fallbackPattern, '', $answer);

        return is_string($strippedFallback) ? rtrim($strippedFallback) : rtrim($answer);
    }

    private function hasExactCachedQuestion(string $question, string $scope, int $profileId): bool
    {
        $sql = rex_sql::factory();
        $rows = $sql->getArray(
            'SELECT id FROM ' . rex::getTable('ai_chat_cache') . ' WHERE scope = :scope AND profile_id = :profile_id AND question = :question AND created_at >= :since LIMIT 1',
            [
                'scope' => $scope,
                'profile_id' => $profileId,
                'question' => $question,
                'since' => $this->cacheValidSince(),
            ],
        );

        return $rows !== [];
    }

    private function normalizeUtf8Text(string $text): string
    {
        if (mb_check_encoding($text, 'UTF-8')) {
            return $text;
        }

        $converted = @iconv('UTF-8', 'UTF-8//IGNORE', $text);
        if (is_string($converted) && $converted !== '') {
            return $converted;
        }

        return $text;
    }

    /**
     * @param array<int, array{content: string, url: string, title: string, similarity: float, source_type: string, source_id: string}> $context
     */
    private function appendSourcesFromContext(string $answer, array $context, string $message, string $scope, bool $showSources): string
    {
        if (!$showSources) {
            return $answer;
        }

        $sources = $this->collectDisplaySources($context, $message, $scope);
        if ($sources === []) {
            return $answer;
        }

        $sourcesTitle = (string) rex_addon::get('ai_chat')->getConfig('sources_title', 'Links:');
        $answer .= "\n\n**" . $sourcesTitle . "**\n";
        foreach ($sources as $url => $title) {
            $answer .= "- [$title]($url)\n";
        }

        return $answer;
    }

    /**
     * @param array<int, array{content: string, url: string, title: string, similarity: float, source_type: string, source_id: string}> $context
     * @return array<string, string>
     */
    private function collectDisplaySources(array $context, string $message, string $scope): array
    {
        // Datierte Meldungen, die aelter als ein Jahr sind oder nur Vergangenes nennen, nicht als
        // Link anbieten - sie beschreiben einen frueheren Stand (Schliessungen, Termine …)
        $context = array_values(array_filter($context, function (array $item): bool {
            $dated = $this->datedContextInfo($item);

            return null === $dated || $dated['factor'] >= 1.0;
        }));
        if ($context === []) {
            return [];
        }

        $sorted = $context;
        usort($sorted, static fn(array $a, array $b): int => $b['similarity'] <=> $a['similarity']);

        // Unterhalb dieser Schwelle ist der beste Treffer so schwach, dass ein Link
        // eher irreführend als hilfreich wäre (z.B. thematisch zufällige Seite bei
        // einer Anfrage, zu der es keinen wirklich passenden Inhalt gibt).
        $topSimilarity = $sorted[0]['similarity'];
        if ($topSimilarity < 0.20) {
            return [];
        }

        $messageTokens = $this->extractRelevantTokens($message);
        // Woerter, die in JEDEM Kontext-Treffer vorkommen (typisch: Name der Organisation,
        // „FVN“, „Verband“), unterscheiden nichts - sie machten sonst jeden Treffer
        // „relevant“ und fuehrten zu Links ohne Bezug zur Frage.
        if (count($sorted) >= 3 && count($messageTokens) > 1) {
            $discriminative = array_values(array_filter($messageTokens, function (string $token) use ($sorted): bool {
                foreach ($sorted as $item) {
                    $text = strtolower($item['title'] . ' ' . $this->stripIndexMetadataPrefix($item['content']) . ' ' . $this->stripUrlHost($item['url']));
                    if ('' === $token || !$this->tokenMatchesText($text, $token)) {
                        return true;
                    }
                }

                return false;
            }));
            if ([] !== $discriminative) {
                $messageTokens = $discriminative;
            }
        }
        $relevantSorted = [];
        foreach ($sorted as $item) {
            if ($messageTokens === []) {
                $relevantSorted[] = $item;
                continue;
            }

            // content/url roh verwenden wuerde auf einer Ein-Domain-Site jeden Treffer allein
            // durch den eigenen Host trivial "relevant" erscheinen lassen (siehe
            // stripIndexMetadataPrefix()/stripUrlHost()).
            $text = strtolower($item['title'] . ' ' . $this->stripIndexMetadataPrefix($item['content']) . ' ' . $this->stripUrlHost($item['url']));
            $matches = 0;
            foreach ($messageTokens as $token) {
                if ($token === '') {
                    continue;
                }
                if ($this->tokenMatchesText($text, $token)) {
                    $matches++;
                }
            }

            if ($matches > 0 || $item['source_type'] === 'forcal_entry') {
                $relevantSorted[] = $item;
            }
        }

        if ($relevantSorted === []) {
            // Kein einziger Kandidat teilt ein Wort mit der Frage: nur bei wirklich hoher
            // semantischer Ähnlichkeit trotzdem einen Link anbieten, sonst lieber keinen.
            if ($topSimilarity < 0.35) {
                return [];
            }

            $relevantSorted = $sorted;
        }

        // Treffer, deren TITEL die Frage trifft (Name einer Person, Seite „Geschäftsstelle“), zuerst und
        // unabhaengig von der Aehnlichkeit: sonst gewann z. B. bei „Was macht Palapies-Ziehn?“ eine News,
        // die ihn nur als Pressekontakt nennt, gegen seinen eigenen Eintrag.
        $titleHits = [];
        foreach ($relevantSorted as $i => $item) {
            $title = strtolower($item['title']);
            $titleHits[$i] = 0;
            foreach ($messageTokens as $token) {
                if ('' !== $token && $this->tokenMatchesText($title, $token)) {
                    ++$titleHits[$i];
                }
            }
        }
        $order = array_keys($relevantSorted);
        usort($order, static fn (int $a, int $b): int => [$titleHits[$b], $relevantSorted[$b]['similarity']] <=> [$titleHits[$a], $relevantSorted[$a]['similarity']]);
        $sorted = array_map(static fn (int $i): array => $relevantSorted[$i], $order);
        $titleMatched = array_map(static fn (int $i): bool => $titleHits[$i] > 0, $order);
        $maxSources = 3;
        $selected = [];

        if ($scope === 'frontend' && $this->hasForcalIntent($message)) {
            foreach ($sorted as $item) {
                if ($item['source_type'] !== 'forcal_entry') {
                    continue;
                }

                $selected[] = $item;
                if (count($selected) >= $maxSources) {
                    break;
                }
            }
        }

        if ($selected === []) {
            $topSimilarity = max(array_map(static fn (array $item): float => (float) $item['similarity'], $sorted));
            $minSimilarity = max(0.18, $topSimilarity * 0.72);

            foreach ($sorted as $k => $item) {
                if (count($selected) >= $maxSources) {
                    break;
                }

                $similarity = $item['similarity'];
                if ($similarity < $minSimilarity && count($selected) > 0 && !$titleMatched[$k]) {
                    continue;
                }

                $selected[] = $item;
            }
        }

        // $selected ist an dieser Stelle nie leer: der Block oben haengt bei nicht-leerem
        // $sorted (garantiert, siehe oben) beim ersten Schleifendurchlauf immer ein Element an.
        //
        // $selected kann mehrere Eintraege fuer DIESELBE Seite enthalten: (a) mehrere
        // Embedding-Chunks desselben Artikels koennen unabhaengig voneinander unter den
        // Top-Treffern landen, oder (b) dieselbe Seite wurde ueber zwei Indexierungs-Quellen
        // gleichzeitig erfasst (z.B. "Struktur" UND "Sitemap" beide aktiv, siehe Einstellungen
        // -> Indexierung) und landet dadurch mit LEICHT UNTERSCHIEDLICHER URL (z.B. einmal
        // yrewrite-Pfad, einmal Sitemap-URL) als zwei separate Zeilen im Index. Ohne die
        // Normalisierung/Dedupe unten erschien dieselbe Seite dann als 2-3 fast identisch
        // aussehende "Quellen"-Links hintereinander (siehe Nutzer-Report: dreimal derselbe
        // Linktext "KLXM macht Weihnachtsferien").
        $sources = [];
        $seenTitles = [];
        foreach ($selected as $item) {
            $url = trim($item['url']);
            $title = trim($item['title']);
            if ($url === '' || $title === '') {
                continue;
            }

            // Interne Platzhalter-Schemas (z.B. "yform://tabelle/123/slug" oder "forcal://entry/123")
            // sind Fallback-Werte für nicht konfigurierte URL-Zuordnungen (siehe YForm-Mappings-Seite)
            // und wurden nie in eine echte, aufrufbare Frontend-URL übersetzt. Als klickbarer Link
            // sind sie für Website-Besucher immer kaputt/bedeutungslos - lieber komplett weglassen.
            if (preg_match('/^https?:\/\//i', $url) !== 1) {
                continue;
            }

            // URL normalisieren (Query-String/Fragment/trailing Slash weg, lowercase Host) - fängt
            // Duplikate ab, die sich nur in ?utm=..., #anchor oder einem trailing "/" unterscheiden.
            $normalizedUrl = $this->normalizeUrlForDeduplication($url);

            // Zusätzlich per (normalisiertem) Titel entdoppeln: zwei Zeilen mit erkennbar
            // demselben Seitentitel aber technisch unterschiedlicher URL (Fall b oben) sind für
            // den Besucher trotzdem "derselbe Link" - lieber den ähnlichsten (zuerst gesehenen,
            // da $selected bereits nach Similarity sortiert ist) statt beide zu zeigen.
            $normalizedTitle = mb_strtolower(trim($title));
            if (isset($seenTitles[$normalizedTitle]) || isset($sources[$normalizedUrl])) {
                continue;
            }
            $seenTitles[$normalizedTitle] = true;

            $sources[$normalizedUrl] = ['url' => $url, 'title' => $title];
        }

        return array_combine(
            array_map(static fn(array $s): string => $s['url'], $sources),
            array_map(static fn(array $s): string => $s['title'], $sources),
        );
    }

    /**
     * Normalisiert eine URL für den Duplikat-Vergleich in collectDisplaySources() - NICHT für
     * die Anzeige/den Klick selbst (dafür bleibt die Original-URL erhalten). Entfernt
     * Query-String, Fragment und einen trailing "/", vereinheitlicht Schema/Host auf
     * Kleinschreibung - fängt damit z.B. "https://x.de/seite/" vs. "https://X.de/seite" als
     * dieselbe Seite ab, ohne eine echte URL-Normalisierungs-Bibliothek zu benötigen.
     */
    private function normalizeUrlForDeduplication(string $url): string
    {
        $parts = parse_url($url);
        if (!is_array($parts)) {
            return mb_strtolower(trim($url));
        }

        $scheme = mb_strtolower((string) ($parts['scheme'] ?? ''));
        $host = mb_strtolower((string) ($parts['host'] ?? ''));
        $path = rtrim((string) ($parts['path'] ?? ''), '/');

        return $scheme . '://' . $host . $path;
    }

    /**
     * Korrigiert Tippfehler in einer Suchanfrage anhand des Wortschatzes der Website (Titel und Inhalte
     * im Such-Index, nur die oeffentlich durchsuchbaren Typen): Woerter ab 4 Zeichen, die dort nicht
     * vorkommen, werden durch das naechste bekannte Wort ersetzt – Abstand 1, ab 8 Zeichen 2; ein
     * Buchstabendreher („Kemepn“ → „Kempen“) zaehlt als ein Fehler; bei Gleichstand das haeufigere Wort.
     * Lange Woerter, die zwar vorkommen, aber viel seltener als ein fast gleiches (Faktor 30), gelten
     * ebenfalls als Tippfehler. Umschreibungen ohne Umlaute („ae“, „ss“) gelten als gleich. Zahlen und
     * Fuellwoerter bleiben unveraendert.
     *
     * @param list<string> $sourceTypes durchsuchbare Typen (leer = alle)
     * @return string|null korrigierte Anfrage oder null, wenn nichts zu korrigieren war
     */
    public function correctSearchQuery(string $query, array $sourceTypes = []): ?string
    {
        $vocabulary = $this->getSearchVocabulary($sourceTypes);
        if ([] === $vocabulary) {
            return null;
        }
        $stop = array_flip($this->getGermanStopwords());
        $changed = false;
        $result = preg_replace_callback('/[\p{L}\p{N}]+/u', function (array $m) use ($vocabulary, $stop, &$changed): string {
            $word = $m[0];
            $lower = mb_strtolower($word, 'UTF-8');
            $length = mb_strlen($lower, 'UTF-8');
            if ($length < 4 || isset($stop[$lower]) || preg_match('/\d/', $lower)) {
                return $word;
            }
            $known = $vocabulary[$lower] ?? 0;
            // Bekannte Woerter bleiben – ausser lange, seltene Schreibweisen eines viel haeufigeren Wortes
            // (Tippfehler, die selbst in Texten stehen: „Geschäftstelle“ 11× neben „Geschäftsstelle“ 543×)
            if ($known > 0 && $length < 8) {
                return $word;
            }
            $best = $this->closestVocabularyWord($lower, $vocabulary);
            if (null === $best && 0 === $known && null !== ($split = $this->splitCompoundWord($lower, $vocabulary))) {
                // Zusammengeschriebene Suchbegriffe („kreissolingen“ → „kreis solingen“)
                $changed = true;
                return $split;
            }
            if (null === $best || ($known > 0 && ($vocabulary[$best] ?? 0) < 30 * $known)) {
                return $word;
            }
            // Landet die Korrektur selbst auf einer seltenen Schreibweise („Geschaeftstelle“ → „Geschäftstelle“),
            // zur viel haeufigeren weitergehen („Geschäftsstelle“)
            if (mb_strlen($best, 'UTF-8') >= 8) {
                $better = $this->closestVocabularyWord($best, $vocabulary);
                if (null !== $better && ($vocabulary[$better] ?? 0) >= 30 * ($vocabulary[$best] ?? 0)) {
                    $best = $better;
                }
            }
            $changed = true;
            // Schreibweise uebernehmen: grosser Anfangsbuchstabe bleibt gross
            return mb_strtoupper(mb_substr($word, 0, 1, 'UTF-8'), 'UTF-8') === mb_substr($word, 0, 1, 'UTF-8')
                ? mb_strtoupper(mb_substr($best, 0, 1, 'UTF-8'), 'UTF-8') . mb_substr($best, 1, null, 'UTF-8')
                : $best;
        }, $query);

        return $changed && is_string($result) ? $result : null;
    }

    /**
     * Teilt ein unbekanntes Wort in zwei bekannte, häufige Wörter (jeweils mindestens 4 Buchstaben).
     *
     * @param array<string, int> $vocabulary Wort => Haeufigkeit
     */
    private function splitCompoundWord(string $word, array $vocabulary): ?string
    {
        $length = mb_strlen($word, 'UTF-8');
        if ($length < 8) {
            return null;
        }
        $best = null;
        $bestScore = 0;
        for ($i = 4; $i <= $length - 4; ++$i) {
            $left = mb_substr($word, 0, $i, 'UTF-8');
            $right = mb_substr($word, $i, null, 'UTF-8');
            $score = min($vocabulary[$left] ?? 0, $vocabulary[$right] ?? 0);
            if ($score >= 3 && $score > $bestScore) {
                $best = $left . ' ' . $right;
                $bestScore = $score;
            }
        }

        return $best;
    }

    /**
     * @param array<string, int> $vocabulary Wort => Haeufigkeit
     */
    private function closestVocabularyWord(string $word, array $vocabulary): ?string
    {
        // Umlaute und ß wie auf Tastaturen ohne Umlaute schreiben („Geschaeftsstelle“ = „Geschäftsstelle“),
        // dann Byte-Vergleich (levenshtein() zaehlt Bytes, uebrige Sonderzeichen als ein Zeichen)
        $latin = static fn (string $s): string => (string) mb_convert_encoding(strtr($s, ['ä' => 'ae', 'ö' => 'oe', 'ü' => 'ue', 'ß' => 'ss']), 'ISO-8859-1', 'UTF-8');
        $needle = $latin($word);
        $length = strlen($needle);
        $maxDistance = $length >= 8 ? 2 : 1;
        $best = null;
        $bestDistance = $maxDistance + 1;
        $bestCount = 0;
        foreach ($vocabulary as $candidate => $count) {
            $candidate = (string) $candidate;
            if ($candidate === $word) {
                continue;
            }
            $other = $latin($candidate);
            if (abs(strlen($other) - $length) > $maxDistance) {
                continue;
            }
            $distance = levenshtein($needle, $other);
            // Buchstabendreher zaehlen bei levenshtein() doppelt – nur fuer knappe Faelle genauer rechnen
            if ($distance > $maxDistance && $distance <= 2 * $maxDistance) {
                $distance = self::transpositionDistance($needle, $other);
            }
            if ($distance < $bestDistance || ($distance === $bestDistance && $count > $bestCount)) {
                $best = $candidate;
                $bestDistance = $distance;
                $bestCount = $count;
            }
        }

        return $bestDistance <= $maxDistance ? $best : null;
    }

    /** Editierabstand mit Vertauschung benachbarter Zeichen als einem Schritt (optimal string alignment). */
    private static function transpositionDistance(string $a, string $b): int
    {
        $la = strlen($a);
        $lb = strlen($b);
        $d = [];
        for ($i = 0; $i <= $la; ++$i) {
            $d[$i][0] = $i;
        }
        for ($j = 0; $j <= $lb; ++$j) {
            $d[0][$j] = $j;
        }
        for ($i = 1; $i <= $la; ++$i) {
            for ($j = 1; $j <= $lb; ++$j) {
                $cost = $a[$i - 1] === $b[$j - 1] ? 0 : 1;
                $d[$i][$j] = min($d[$i - 1][$j] + 1, $d[$i][$j - 1] + 1, $d[$i - 1][$j - 1] + $cost);
                if ($i > 1 && $j > 1 && $a[$i - 1] === $b[$j - 2] && $a[$i - 2] === $b[$j - 1]) {
                    $d[$i][$j] = min($d[$i][$j], $d[$i - 2][$j - 2] + 1);
                }
            }
        }

        return $d[$la][$lb];
    }

    /**
     * Wortschatz der Website fuer die Tippfehler-Korrektur: Woerter ab 4 Zeichen aus Titeln (alle) und
     * Inhalten (ab zwei Vorkommen – einzelne Tippfehler im Text zaehlen nicht als „bekannt“) des Such-Index,
     * nur die gegebenen Typen, mit ihrer Haeufigkeit. Zwischengespeichert, neu aufgebaut sobald sich der Index aendert.
     *
     * @param list<string> $sourceTypes
     * @return array<string, int>
     */
    private function getSearchVocabulary(array $sourceTypes = []): array
    {
        $table = rex::getTable('ai_chat_index');
        sort($sourceTypes);
        $typeWhere = '';
        if ([] !== $sourceTypes) {
            $sql = rex_sql::factory();
            $typeWhere = ' AND source_type IN (' . implode(',', array_map(static fn (string $t): string => $sql->escape($t), $sourceTypes)) . ')';
        }
        try {
            $sig = rex_sql::factory()->getArray('SELECT COUNT(*) n, MAX(updatedate) d FROM ' . $table . ' WHERE 1' . $typeWhere)[0] ?? [];
        } catch (\Throwable) {
            return [];
        }
        $signature = (int) ($sig['n'] ?? 0) . '|' . (string) ($sig['d'] ?? '') . '|2';
        $file = rex_path::addonCache('ai_chat', 'search-vocabulary-' . md5(implode(',', $sourceTypes)) . '.json');
        $cached = is_file($file) ? json_decode((string) rex_file::get($file), true) : null;
        if (is_array($cached) && ($cached['signature'] ?? '') === $signature && is_array($cached['words'] ?? null)) {
            return $cached['words'];
        }
        $stop = array_flip($this->getGermanStopwords());
        $titleWords = [];
        $contentWords = [];
        $lastId = 0;
        do {
            $rows = rex_sql::factory()->getArray('SELECT id, title, source_label, content FROM ' . $table . ' WHERE id > ?' . $typeWhere . ' ORDER BY id LIMIT 1000', [$lastId]);
            foreach ($rows as $row) {
                $lastId = (int) $row['id'];
                foreach ([[(string) $row['title'] . ' ' . (string) $row['source_label'], &$titleWords], [(string) $row['content'], &$contentWords]] as [$text, &$target]) {
                    if (preg_match_all('/[\p{L}]{4,40}/u', mb_strtolower($text, 'UTF-8'), $m)) {
                        foreach ($m[0] as $w) {
                            if (!isset($stop[$w])) {
                                $target[$w] = ($target[$w] ?? 0) + 1;
                            }
                        }
                    }
                }
                unset($target);
            }
        } while (count($rows) === 1000);
        $words = $titleWords;
        foreach ($contentWords as $w => $n) {
            if ($n >= 2 || isset($words[$w])) {
                $words[$w] = ($words[$w] ?? 0) + $n;
            }
        }
        rex_file::put($file, (string) json_encode(['signature' => $signature, 'words' => $words], JSON_UNESCAPED_UNICODE));

        return $words;
    }

    /**
     * Prüft, ob $token in $text vorkommt – exakt oder (bei Wörtern ab 5 Zeichen, z.B. Namen)
     * tolerant gegenüber kleinen Tippfehlern per Levenshtein-Distanz. Verhindert, dass ein
     * einzelner Buchstabendreher (z.B. "Pattrick" statt "Patrick") die Kontext-Erkennung komplett
     * verfehlen lässt, obwohl inhaltlich derselbe Name gemeint ist.
     */
    private function tokenMatchesText(string $text, string $token): bool
    {
        if ($token === '') {
            return false;
        }

        if (str_contains($text, $token)) {
            return true;
        }

        $tokenLength = mb_strlen($token, 'UTF-8');
        if ($tokenLength < 5) {
            return false;
        }

        $maxDistance = $tokenLength >= 8 ? 2 : 1;

        preg_match_all('/[\p{L}\p{N}]+/u', $text, $matches);
        foreach ($matches[0] as $word) {
            if (abs(mb_strlen($word, 'UTF-8') - $tokenLength) > $maxDistance) {
                continue;
            }
            if (levenshtein($token, $word) <= $maxDistance) {
                return true;
            }
        }

        return false;
    }

    /**
     * Bewusst umfangreiche Liste kurzer, hochfrequenter Funktionswörter (Artikel, Pronomen,
     * Präpositionen, Konjunktionen, Hilfsverb-Formen). Ohne diese teilen fast ALLE Nachrichten
     * ("das", "ist", "der", "hast" ...) irgendein Wort mit praktisch jedem indexierten Inhalt,
     * wodurch sowohl der Relevanz-Check als auch SQL-LIKE-Keyword-Suchen faktisch wirkungslos
     * werden und thematisch völlig unpassende Inhalte als "relevant" durchrutschen.
     *
     * @return list<string>
     */
    private function getGermanStopwords(): array
    {
        return [
            'und', 'oder', 'mit', 'dass', 'diese', 'dieser', 'diesen', 'dieses', 'diesem',
            'über', 'dazu', 'dann', 'mehr', 'wird', 'sind', 'werden', 'wurde', 'wurden',
            'der', 'die', 'das', 'des', 'dem', 'den', 'ein', 'eine', 'einer', 'einen', 'einem', 'eines',
            'ich', 'du', 'er', 'sie', 'es', 'wir', 'ihr', 'mich', 'dich', 'sich', 'uns', 'euch',
            'ist', 'war', 'waren', 'bin', 'bist', 'sei', 'seid', 'hat', 'hast', 'habe', 'habt', 'haben', 'hatte', 'hatten',
            'kann', 'kannst', 'können', 'könnte', 'soll', 'sollst', 'sollen', 'sollte', 'muss', 'musst', 'müssen', 'will', 'willst', 'wollen',
            'in', 'an', 'auf', 'bei', 'nach', 'von', 'vom', 'zu', 'zum', 'zur', 'für', 'aus', 'bis', 'als', 'wie', 'wenn', 'weil', 'ob',
            'nicht', 'kein', 'keine', 'auch', 'nur', 'noch', 'schon', 'sehr', 'so', 'aber', 'doch', 'also',
            // Zeit- und Fuellwoerter aus Alltagsfragen („Ist jetzt jemand da?“) - sonst zaehlen Beitraege
            // wie „Jetzt bewerben …“ als passend und landen als Link unter der Antwort
            'jetzt', 'gerade', 'heute', 'morgen', 'gestern', 'momentan', 'derzeit', 'zurzeit', 'bitte', 'jemand', 'etwas', 'gibt', 'geht', 'immer', 'wieder', 'eigentlich', 'einfach', 'genau',
            // Fragewoerter - "was" faellt zwar schon durch den Laengenfilter (<=3 Zeichen), die
            // laengeren Geschwister (wer/wen/wem/wieso/weshalb/wozu/wodurch) aber nicht.
            'wer', 'wen', 'wem', 'wessen', 'wann', 'warum', 'wo', 'wohin', 'woher', 'wozu', 'wodurch', 'wieso', 'weshalb',
            'welche', 'welcher', 'welches', 'welchem', 'welchen',
            // Haeufige "Leichtverben" (machen/tun/geben/gehen/kommen/stehen/sagen/finden) - fuer
            // sich genommen kaum je das eigentlich gesuchte Stichwort, aber lang genug, um den
            // Laengenfilter zu ueberleben, und ohne diese Liste tauchten sie unveraendert als
            // Suchbegriff auf (realer Fall: "was macht KLXM?" durchsuchte woertlich nach "macht",
            // nicht nur nach "klxm").
            'macht', 'mache', 'machst', 'machen', 'machte', 'machten', 'gemacht',
            'tut', 'tue', 'tust', 'tun', 'tat', 'taten', 'getan',
            'gibt', 'gebe', 'gibst', 'geben', 'gab', 'gaben', 'gegeben',
            'geht', 'gehe', 'gehst', 'gehen', 'ging', 'gingen', 'gegangen',
            'kommt', 'komme', 'kommst', 'kommen', 'kam', 'kamen', 'gekommen',
            'steht', 'stehe', 'stehst', 'stehen', 'stand', 'standen', 'gestanden',
            'sagt', 'sage', 'sagst', 'sagen', 'sagte', 'sagten', 'gesagt',
            'findet', 'finde', 'findest', 'finden', 'fand', 'fanden', 'gefunden',
        ];
    }

    /**
     * @return list<string>
     */
    private function extractRelevantTokens(string $message): array
    {
        $normalized = preg_replace('/[^\pL\pN]+/u', ' ', strtolower(trim($message))) ?? '';
        $tokens = preg_split('/\s+/', $normalized, -1, PREG_SPLIT_NO_EMPTY) ?: [];

        $stopwords = $this->getGermanStopwords();
        $filtered = [];
        foreach ($tokens as $token) {
            if (mb_strlen($token, 'UTF-8') <= 3) {
                continue;
            }
            if (in_array($token, $stopwords, true)) {
                continue;
            }
            $filtered[] = $token;
        }

        return array_values(array_unique($filtered));
    }

    private function isShowSourcesEnabled(?ChatProfile $profile): bool
    {
        // Jedes Profil traegt showSources als echten, eigenstaendigen Wert (kein globaler
        // Fallback mehr seit der Hauptprofil-Entflechtung) - ohne aufgeloestes Profil bleibt
        // "an" der sichere Default.
        return null === $profile || $profile->showSources;
    }

    private function validateOrigin(): void
    {
        if (rex::getUser()) {
            return;
        }

        $server = rtrim(rex::getServer(), '/');
        if ($server === '') {
            return;
        }

        $parsed = parse_url($server);
        if (!is_array($parsed) || empty($parsed['host'])) {
            return;
        }

        $serverScheme = strtolower((string) ($parsed['scheme'] ?? 'https'));
        $serverHost = strtolower((string) $parsed['host']);
        $serverPort = isset($parsed['port']) ? (int) $parsed['port'] : $this->defaultPort($serverScheme);

        $origin = rex_server('HTTP_ORIGIN', 'string', '');
        $referer = rex_server('HTTP_REFERER', 'string', '');

        if ($origin !== '') {
            if (!$this->isSameOrigin($origin, $serverScheme, $serverHost, $serverPort)) {
                throw new \Exception('Forbidden');
            }
            return;
        }

        if ($referer !== '') {
            if (!$this->isSameOrigin($referer, $serverScheme, $serverHost, $serverPort)) {
                throw new \Exception('Forbidden');
            }
            return;
        }

        throw new \Exception('Forbidden');
    }

    private function isStatsLoggingEnabled(): bool
    {
        return (bool) rex_addon::get('ai_chat')->getConfig('stats_logging_enabled', true);
    }

    private function recordUsageStat(string $mode, string $scope, string $query, string $status, int $hitCount = 0, ?int $profileId = null): void
    {
        $normalized = trim($this->normalizeStatQuery($query));
        if ($normalized === '') {
            return;
        }

        if (mb_strlen($normalized, 'UTF-8') < 3) {
            return;
        }

        if ($mode === 'search' && $this->updateLastPartialTypingStat($scope, $normalized, $status, $hitCount, $profileId)) {
            return;
        }

        $sql = rex_sql::factory();
        $sql->setTable(rex::getTable('ai_chat_stats'));
        $sql->setValue('mode', $mode);
        $sql->setValue('scope', $scope);
        $sql->setValue('status', $status);
        $sql->setValue('query', $normalized);
        $sql->setValue('normalized_query', $normalized);
        $sql->setValue('hit_count', max(0, (int) $hitCount));
        $sql->setValue('profile_id', $profileId);
        $sql->setValue('created_at', date('Y-m-d H:i:s'));
        $sql->insert();

        if ($mode === 'search') {
            $this->rememberPartialTypingStat($scope, $normalized, (int) $sql->getLastId());
        }

        // Kein separater Cron/Menuepunkt fuer die Bereinigung - dasselbe "gelegentlich
        // beim Schreiben mitputzen"-Muster wie beim Retrieval-Debug-Log (siehe
        // logRetrievalDebug()) und bei ai_chat_ratelimit. Anders als das Retrieval-Log
        // (bewusst kurzlebig, nur bei aktiviertem Debug-Flag) laeuft die Statistik-
        // Erfassung immer - die Aufbewahrungsdauer ist deshalb konfigurierbar statt
        // hart auf 7 Tage gesetzt.
        if (random_int(1, 20) === 1) {
            $retentionDays = max(1, (int) rex_addon::get('ai_chat')->getConfig('stats_retention_days', 90));
            $cutoff = date('Y-m-d H:i:s', time() - $retentionDays * 86400);
            $sql->setQuery('DELETE FROM ' . rex::getTable('ai_chat_stats') . ' WHERE created_at < ?', [$cutoff]);
        }
    }

    private function isRetrievalDebugLoggingEnabled(): bool
    {
        return (bool) rex_addon::get('ai_chat')->getConfig('retrieval_debug_log_enabled', false);
    }

    /**
     * Haelt fest, welche Chunks mit welcher Similarity tatsaechlich in den Kontext einer
     * Chat-Antwort gewandert sind (siehe TODO.md "Vollstaendiges Retrieval-Logging") - anders
     * als recordUsageStat() (nur Modus/Status/Trefferzahl) laesst sich damit gezielt
     * nachvollziehen, WARUM eine bestimmte Seite gefunden oder eben nicht gefunden wurde.
     * Bewusst nur fuer den einen Aufrufer in process() gedacht, nicht fuer die Keyword-Suche
     * (mode=search) - dort gibt es weder Embeddings noch Re-Ranking zu protokollieren.
     *
     * @param array<int, array{content: string, url: string, title: string, similarity: float, source_type: string, source_id: string, source_label?: string, rrf_score_raw?: float, fulltext_rank?: ?int, vector_rank?: ?int}> $context
     */
    private function logRetrievalDebug(string $scope, ?int $profileId, string $query, array $context, bool $sufficientContext): void
    {
        if (!$this->isRetrievalDebugLoggingEnabled()) {
            return;
        }

        $entries = [];
        $hybridSearchUsed = false;
        foreach ($context as $item) {
            $entry = [
                'source_type' => $item['source_type'],
                'source_id' => $item['source_id'],
                'source_label' => (string) ($item['source_label'] ?? ''),
                'title' => $item['title'],
                'url' => $item['url'],
                'similarity' => round($item['similarity'], 4),
                'snippet' => mb_substr($item['content'], 0, 200),
            ];

            // fulltext_rank/vector_rank/rrf_score_raw sind nur gesetzt, wenn dieses Item aus
            // HybridRrfRetrieval stammt (siehe RetrievalStrategyInterface) - die Keys werden
            // unveraendert durch findSimilarContent()/ensure*Context*() durchgereicht.
            if (array_key_exists('rrf_score_raw', $item)) {
                $hybridSearchUsed = true;
                $entry['fulltext_rank'] = $item['fulltext_rank'] ?? null;
                $entry['vector_rank'] = $item['vector_rank'] ?? null;
                $entry['rrf_score_raw'] = round((float) $item['rrf_score_raw'], 6);
            }

            $entries[] = $entry;
        }

        $table = rex::getTable('ai_chat_retrieval_log');
        $sql = rex_sql::factory();
        $sql->setTable($table);
        $sql->setValue('scope', $scope);
        $sql->setValue('query', $query);
        $sql->setValue('context_count', count($entries));
        $sql->setValue('sufficient_context', $sufficientContext ? 1 : 0);
        $sql->setValue('rerank_enabled', $this->isRerankEnabled() ? 1 : 0);
        $sql->setValue('hybrid_search_used', $hybridSearchUsed ? 1 : 0);
        $sql->setValue('context_json', json_encode($entries, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        $sql->setValue('profile_id', $profileId);
        $sql->setValue('created_at', date('Y-m-d H:i:s'));
        $sql->insert();

        // Kein separater Cron/Menuepunkt fuer die Bereinigung - Debug-Log ist kurzlebig per
        // Definition, dasselbe "gelegentlich beim Schreiben mitputzen"-Muster wie bei
        // ai_chat_ratelimit oben in enforceRateLimit().
        if (random_int(1, 20) === 1) {
            $cutoff = date('Y-m-d H:i:s', time() - 7 * 86400);
            $sql->setQuery('DELETE FROM ' . $table . ' WHERE created_at < ?', [$cutoff]);
        }
    }

    /**
     * Live-Suche feuert bei jedem Tastendruck eine neue Anfrage - ohne Entprellung wuerde
     * jede Zwischeneingabe ("S", "Sl", "Slo", ...) als eigene Statistik-Zeile landen.
     * Bisher wurde eine erkannte Zwischeneingabe (Praefix der vorherigen Anfrage desselben
     * Scopes, unter 2.5s seit deren Log-Zeitpunkt) einfach VERWORFEN - der Haken dabei: die
     * tatsaechlich fertig getippte Anfrage ist selbst fast immer ein Praefix-Fortsatz der
     * vorletzten Zwischeneingabe und wurde dadurch GENAUSO verworfen, sodass am Ende
     * ueberhaupt keine Zeile fuer diese Suche entstand (Bugreport: eine Suche nach
     * "Slowenien" ohne Treffer tauchte trotzdem nirgends in der Statistik auf). Aktualisiert
     * jetzt stattdessen die zuletzt fuer dieses Scope geloggte Zeile in-place, statt sie zu
     * verwerfen - am Ende einer Tipp-Sequenz steht dadurch garantiert die tatsaechlich
     * finale Anfrage in der Statistik.
     *
     * @return bool true, wenn eine bestehende Zeile aktualisiert wurde (Aufrufer darf dann
     *              das eigentliche INSERT ueberspringen).
     */
    private function updateLastPartialTypingStat(string $scope, string $query, string $status, int $hitCount, ?int $profileId): bool
    {
        if (session_status() === PHP_SESSION_NONE) {
            @session_start();
        }

        $key = 'ai_chat_last_stat_' . $scope;
        $state = $_SESSION[$key] ?? null;
        if (!is_array($state)) {
            return false;
        }

        $previousQuery = (string) ($state['query'] ?? '');
        $previousTime = (float) ($state['time'] ?? 0.0);
        $previousRowId = (int) ($state['row_id'] ?? 0);
        $now = microtime(true);

        if ($previousRowId <= 0 || $previousQuery === '' || ($now - $previousTime) >= 2.5) {
            return false;
        }

        $prefixMatch = str_starts_with($query, $previousQuery) || str_starts_with($previousQuery, $query);
        if (!$prefixMatch) {
            return false;
        }

        $sql = rex_sql::factory();
        $sql->setTable(rex::getTable('ai_chat_stats'));
        $sql->setWhere(['id' => $previousRowId]);
        $sql->setValue('status', $status);
        $sql->setValue('query', $query);
        $sql->setValue('normalized_query', $query);
        $sql->setValue('hit_count', max(0, $hitCount));
        $sql->setValue('profile_id', $profileId);
        $sql->setValue('created_at', date('Y-m-d H:i:s'));
        $sql->update();

        $_SESSION[$key] = ['query' => $query, 'time' => $now, 'row_id' => $previousRowId];

        return true;
    }

    private function rememberPartialTypingStat(string $scope, string $query, int $rowId): void
    {
        if (session_status() === PHP_SESSION_NONE) {
            @session_start();
        }

        $_SESSION['ai_chat_last_stat_' . $scope] = ['query' => $query, 'time' => microtime(true), 'row_id' => $rowId];
    }

    private function normalizeStatQuery(string $query): string
    {
        $cleaned = preg_replace('/\s+/u', ' ', trim((string) $query));
        $cleaned = preg_replace('/\s+(\?|\!|\.|,|;|:)/u', '$1', (string) $cleaned);
        $cleaned = trim((string) $cleaned);

        return $cleaned === '' ? '' : $cleaned;
    }

    /** @param string $bucket '' = KI-Anfragen (Grenze rate_limit je Minute), 'search' = schnelle Suche (6-fach, mindestens 60) */
    private function checkRateLimit(string $bucket = ''): void
    {
        if (rex::getUser() && rex::getUser()->isAdmin()) {
            return;
        }

        $limit = (int) rex_addon::get('ai_chat')->getConfig('rate_limit', 10);
        if ($limit <= 0) {
            return;
        }
        if ('search' === $bucket) {
            $limit = max(60, $limit * 6);
        }

        if (session_status() === PHP_SESSION_NONE) {
            @session_start();
        }

        $sessionId = (string) session_id() . ('' !== $bucket ? '|' . $bucket : ''); // eigener Zähler je Kontingent
        $ip = UpkeepBridge::clientIp() ?: '0.0.0.0';

        $sql = rex_sql::factory();
        $table = rex::getTable('ai_chat_ratelimit');

        $oneMinuteAgo = date('Y-m-d H:i:s', time() - 60);
        $sql->setQuery('SELECT COUNT(*) as count FROM ' . $table . ' WHERE ip = ? AND session_id = ? AND created_at >= ?', [$ip, $sessionId, $oneMinuteAgo]);
        $count = (int) $sql->getValue('count');

        if ($count >= $limit) {
            UpkeepBridge::report('rate_limit', 'low', 'AI Chat: Anfragelimit der Sitzung überschritten');
            throw new \Exception('Zu viele Anfragen. Bitte warten Sie einen Moment.');
        }

        // Zusätzlich je IP über alle Sessions: Clients ohne Cookies (Bots, Skripte) bekommen bei jeder
        // Anfrage eine neue Session und würden die Grenze oben sonst nie erreichen. Großzügiger
        // (3-fach), damit mehrere Besucher hinter einer gemeinsamen IP (Büro, Mobilfunk) nicht stören.
        $sql->setQuery(
            'SELECT COUNT(*) as count FROM ' . $table . ' WHERE ip = ? AND created_at >= ? AND session_id ' . ('search' === $bucket ? 'LIKE' : 'NOT LIKE') . ' ?',
            [$ip, $oneMinuteAgo, '%|search'],
        );
        if ((int) $sql->getValue('count') >= $limit * 3) {
            // Viele Sitzungen von einer IP: typisch für Skripte ohne Cookies – zählt bei upkeep für Sperren
            UpkeepBridge::report('rate_limit_ip', 'medium', 'AI Chat: Anfragelimit der IP überschritten');
            throw new \Exception('Zu viele Anfragen. Bitte warten Sie einen Moment.');
        }

        $sql->setTable($table);
        $sql->setValue('ip', $ip);
        $sql->setValue('session_id', $sessionId);
        $sql->setValue('created_at', date('Y-m-d H:i:s'));
        $sql->insert();

        if (rand(1, 20) === 1) {
            $sql->setQuery('DELETE FROM ' . $table . ' WHERE created_at < ?', [$oneMinuteAgo]);
        }
    }

    private function isSameOrigin(string $value, string $serverScheme, string $serverHost, int $serverPort): bool
    {
        $parts = parse_url($value);
        if (!is_array($parts) || empty($parts['host'])) {
            return false;
        }

        $scheme = strtolower((string) ($parts['scheme'] ?? 'https'));
        $host = strtolower((string) $parts['host']);
        $port = isset($parts['port']) ? (int) $parts['port'] : $this->defaultPort($scheme);

        return $scheme === $serverScheme && $host === $serverHost && $port === $serverPort;
    }

    private function defaultPort(string $scheme): int
    {
        return $scheme === 'http' ? 80 : 443;
    }

    private function getRagCandidateLimit(int $limit, bool $hasUrlContext): int
    {
        $default = $hasUrlContext ? 800 : 1500;
        $configured = (int) rex_addon::get('ai_chat')->getConfig('rag_candidate_limit', $default);
        $min = max(20, $limit);
        // Bewusst großzügig: Ein zu niedriges Limit schneidet relevante, aber selten
        // aktualisierte Inhalte (z.B. eine Kontaktseite) vor dem Ähnlichkeitsvergleich
        // komplett ab, was zu scheinbar zufälligen Treffern führt.
        $max = $hasUrlContext ? 2500 : 6000;

        return max($min, min($configured, $max));
    }

    private function getCacheCandidateLimit(): int
    {
        $configured = (int) rex_addon::get('ai_chat')->getConfig('cache_candidate_limit', 300);

        return max(50, min($configured, 2000));
    }

    /**
     * Schlanker Einstiegspunkt fuer die serverseitig gerenderte, paginierte Suchseite
     * (install/module/output.php) - bewusst NICHT process() wiederverwendet, dessen voller
     * Guard-Stack (Datenschutz-/Prompt-/Code-Injection-Schutz, Nachrichtenlaengen-Validierung,
     * History-Verarbeitung) auf den Chat-Pfad zugeschnitten ist und fuer eine reine
     * Keyword-Suche ueber einen GET-Parameter unnoetigen Overhead/unpassende Reaktionen
     * bedeuten wuerde (z.B. wuerde der Code-Injection-Guard bei einer Suche nach echtem
     * Code-Vokabular anschlagen, das in einer Chat-Nachricht verdaechtig waere, in einer
     * Websitesuche aber ein legitimer Suchbegriff ist). Durchlaeuft NUR Rate-Limit und
     * Spam-/Nonsense-Erkennung (Nutzer-Entscheidung), plus dieselbe Profil-Aufloesung/
     * Frontend-Zugriffskontrolle wie process() - sonst koennte die neue Seite Inhalte eines
     * fuer die aktuelle Domain/Rolle gar nicht sichtbaren Profils durchsuchbar machen.
     *
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public function searchPaginated(array $input): array
    {
        $message = (string) ($input['message'] ?? '');

        [$ipGateConfigured, $ipAllowed] = self::resolveIpTestGate();
        $ipTestModeActive = $ipGateConfigured && $ipAllowed;

        // Gleiche Profil-Aufloesung wie process() (Zeile ~252-265) fuer einen echten
        // Website-Besucher: Domain/Sprache/Rolle bestimmen, welches Profil (und damit
        // welcher Wissens-Scope) sichtbar ist. Die Suchseite hat keinen authentifizierten
        // Backend-Nutzer/keine Client-profile_id wie der Chat-Test-Dialog - sie laeuft
        // immer als "echter Besucher an dieser Stelle".
        $profile = (new ProfileResolver())->resolveForFrontend(
            self::resolveCurrentFrontendDomain(),
            rex_clang::getCurrentId(),
            self::getAuthenticatedBackendUser(),
            $ipTestModeActive,
        );

        if ($ipGateConfigured && !$ipAllowed && null === self::getAuthenticatedBackendUser()) {
            return [
                'mode' => 'search',
                'query' => '',
                'hits' => [],
                'total' => 0,
                'filters' => ['source_types' => [], 'labels' => []],
            ];
        }

        $frontendDenial = $this->resolveFrontendAccessDenial('search', $profile);
        if (null !== $frontendDenial) {
            $frontendDenial['total'] = 0;

            return $frontendDenial;
        }

        try {
            $this->checkRateLimit();
        } catch (\Exception $e) {
            return [
                'mode' => 'search',
                'query' => trim($message),
                'hits' => [],
                'total' => 0,
                'filters' => ['source_types' => [], 'labels' => []],
                'privacy_warning_message' => $e->getMessage(),
            ];
        }

        if ($this->looksLikeNonsenseQuery($message)) {
            return [
                'mode' => 'search',
                'query' => trim($message),
                'hits' => [],
                'total' => 0,
                'filters' => ['source_types' => [], 'labels' => []],
                'nonsense_query' => true,
            ];
        }

        $spamGuard = $this->evaluateSpamGuard($message);
        if ($spamGuard['blocked']) {
            return [
                'mode' => 'search',
                'query' => trim($message),
                'hits' => [],
                'total' => 0,
                'filters' => ['source_types' => [], 'labels' => []],
                'privacy_warning_message' => $spamGuard['message'],
            ];
        }

        // Anders als das JS-Overlay (Live-Tippen vs. explizites Abschicken) gibt es auf der
        // serverseitig gerenderten Seite kein "Live-Tippen" - jeder Seitenaufruf mit einem
        // Suchbegriff ist bereits ein bewusstes Abschicken (Formular-Submit/Link-Klick).
        // Die erweiterte Vektorsuche wird deshalb hier immer aktiviert, sofern ein
        // AI-Provider konfiguriert ist - AiServiceFactory::create() liefert bei fehlendem
        // Provider intern eine no-op-taugliche Instanz, search()s bestehender
        // Try/Catch-Fallback (siehe dortiger Kommentar) faengt einen Provider-Ausfall
        // ohnehin lautlos ab.
        $aiService = AiServiceFactory::create();
        $input['extended'] = true;

        return $this->search($message, $input, 'frontend', $profile, $aiService);
    }

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    /**
     * Typen, die die Suche fuer diesen Bereich durchsuchen darf (frontend: Artikel, Sitemap, freigegebene
     * Inhalte und die eigenen Typen des Profils; andere Bereiche: keine).
     *
     * @return list<string>
     */
    private function searchSourceTypes(string $scope, ?ChatProfile $profile = null): array
    {
        if ($scope !== 'frontend') {
            return [];
        }

        return array_values(array_unique(array_merge(
            ['article', 'sitemap_url'],
            $this->getEnabledFrontendProviderSourceTypes(),
            $this->getProfileExclusiveSourceTypes($profile),
        )));
    }

    private function search(string $query, array $input, string $scope, ?ChatProfile $profile = null, ?AiServiceInterface $aiService = null): array
    {
        $needle = trim($query);
        $limit = (int) ($input['limit'] ?? 20);
        $limit = max(5, min($limit, 50));
        // Offset ist unabhaengig vom Limit (Modul/Seite reicht z.B. page=2,limit=20
        // als offset=20 durch) - siehe searchPaginated() fuer den Aufrufer, der das
        // aus einer Seitenzahl berechnet. Das bestehende JS-Overlay schickt nie
        // einen offset, faellt also immer auf 0 zurueck (identisches Verhalten wie
        // vor dieser Erweiterung).
        $offset = max(0, (int) ($input['offset'] ?? 0));
        $terms = $this->extractStemmedSearchTerms($needle);

        $allowedSourceTypes = $this->searchSourceTypes($scope, $profile);

        if ($allowedSourceTypes === []) {
            rex_logger::logError(E_USER_WARNING, 'AiChat Search: Unknown scope "' . $scope . '". Returning empty result.', __FILE__, __LINE__);
            return [
                'mode' => 'search',
                'query' => $needle,
                'hits' => [],
                'total' => 0,
                'filters' => [
                    'source_types' => [],
                    'labels' => [],
                ],
                'summary' => null,
                'summary_available' => false,
            ];
        }

        $selectedTypes = $this->extractSourceTypes($input);

        if ($needle === '') {
            return [
                'mode' => 'search',
                'query' => '',
                'hits' => [],
                'total' => 0,
                'filters' => [
                    'source_types' => [],
                    'labels' => [],
                ],
                'summary' => null,
                'summary_available' => false,
            ];
        }

        $sql = rex_sql::factory();
        $table = rex::getTable('ai_chat_index');
        $typePlaceholders = implode(', ', array_fill(0, count($allowedSourceTypes), '?'));
        $params = $allowedSourceTypes;
        $textClauses = [];

        if ($terms === []) {
            $like = '%' . $needle . '%';
            $textClauses[] = '(title LIKE ? OR content LIKE ? OR url LIKE ?)';
            $params[] = $like;
            $params[] = $like;
            $params[] = $like;
        } else {
            foreach ($terms as $term) {
                $like = '%' . $term['original'] . '%';
                $textClauses[] = '(title LIKE ? OR content LIKE ? OR url LIKE ?)';
                $params[] = $like;
                $params[] = $like;
                $params[] = $like;

                // Stamm zusaetzlich als eigene Klausel, NICHT als Ersatz fuer das
                // Original - "Waermepumpen" soll weiterhin exakt "Waermepumpen"
                // treffen UND zusaetzlich "Waermepumpe" (siehe scoreSearchHit(), das
                // einen reinen Stamm-Treffer niedriger gewichtet als einen exakten).
                foreach (array_filter([$term['stem'] ?? null, $term['stem_alt'] ?? null]) as $stemValue) {
                    $stemLike = '%' . $stemValue . '%';
                    $textClauses[] = '(title LIKE ? OR content LIKE ? OR url LIKE ?)';
                    $params[] = $stemLike;
                    $params[] = $stemLike;
                    $params[] = $stemLike;
                }
            }
        }

        $textWhere = implode(' OR ', $textClauses);

        // Selbes Profil-Scope-Prinzip wie findSimilarContent() (siehe dortiger
        // Kommentar) - ohne das wuerde die Live-Suche gar keine Profil-Grenze kennen.
        $profileWhere = '';
        if (null !== $profile) {
            $visibleProfileIds = array_values(array_unique(array_merge([$profile->id], $profile->includeProfileIds)));
            $profileWhere = ' AND (profile_id IN (' . implode(', ', array_fill(0, count($visibleProfileIds), '?')) . ') OR profile_id IS NULL)';
            $params = array_merge($params, $visibleProfileIds);
        }

        // Nur von der neuen paginierten Suchseite genutzt (install/module/output.php) -
        // das bestehende JS-Overlay schickt nie date_from/date_to, $dateWhere bleibt dort
        // immer leer (No-Op, identisches Verhalten wie vor diesem Feature). Anders als beim
        // Offset ist ein Datumsfilter direkt in der SQL-Query unproblematisch: er schraenkt
        // den Kandidatenpool selbst ein, statt eine nachtraegliche Seiten-Zaehlung zu
        // verfaelschen - Seite 1 und Seite 2 einer datumsgefilterten Suche sehen dieselbe,
        // bereits eingeschraenkte Grundgesamtheit.
        [$dateFrom, $dateTo] = $this->extractDateRange($input);
        $dateWhere = '';
        if (null !== $dateFrom) {
            $dateWhere .= ' AND updatedate >= ?';
            $params[] = $dateFrom . ' 00:00:00';
        }
        if (null !== $dateTo) {
            $dateWhere .= ' AND updatedate <= ?';
            $params[] = $dateTo . ' 23:59:59';
        }

        $rows = $sql->getArray(
            'SELECT id, source_type, title, content, url, updatedate
                                        , source_id, source_label, image_url
             FROM ' . $table . '
             WHERE source_type IN (' . $typePlaceholders . ')
               AND (' . $textWhere . ')' . $profileWhere . $dateWhere . '
             ORDER BY updatedate DESC, id DESC
             LIMIT 300',
            $params,
        );

        $addon = rex_addon::get('ai_chat');
        $providerRegistry = new ContentProviderRegistry();

        $facets = [];
        $labelFacets = [];
        $selectedLabels = $this->extractSourceLabels($input);
        $candidatesBySource = [];

        foreach ($rows as $row) {
            $sourceType = (string) ($row['source_type'] ?? 'unknown');
            if ($sourceType === '') {
                $sourceType = 'unknown';
            }

            $sourceId = (string) ($row['source_id'] ?? '');
            if ($sourceId === '') {
                $sourceId = (string) ($row['id'] ?? '');
            }
            $sourceKey = $sourceType . '|' . $sourceId;
            $sourceLabel = trim((string) ($row['source_label'] ?? ''));

            $title = (string) ($row['title'] ?? 'Ohne Titel');
            $content = (string) ($row['content'] ?? '');
            $url = (string) ($row['url'] ?? '');

            $score = $this->scoreSearchHit($needle, $title, $content, $url, $terms);

            if ($score <= 0.0) {
                continue;
            }

            $candidate = [
                'id' => (string) ($row['id'] ?? ''),
                'type' => $sourceType,
                'type_label' => $this->getSourceTypeLabel($sourceType),
                'icon_svg' => $providerRegistry->getSearchIconSvgForSourceType($addon, $sourceType),
                'title' => $title,
                'url' => $url,
                // Snippet-Hervorhebung nutzt bewusst nur die Original-Wortformen, nicht
                // die Staemme: der Nutzer sieht im Snippet den echten Seitentext, ein
                // Highlighting auf dem (moeglicherweise gar nicht als eigenstaendiges
                // Wort vorkommenden) Stamm waere verwirrend statt hilfreich.
                'snippet' => $this->createSnippet($content, $needle, array_column($terms, 'original')),
                'updatedate' => (string) ($row['updatedate'] ?? ''),
                'score' => $score,
                'source_id' => $sourceId,
                'label' => '' !== $sourceLabel ? $sourceLabel : null,
                'image_url' => '' !== trim((string) ($row['image_url'] ?? '')) ? (string) $row['image_url'] : null,
            ];

            if (trim($candidate['icon_svg']) === '') {
                $candidate['icon_svg'] = $this->getDefaultSourceTypeIconSvg($sourceType);
            }

            if (!isset($candidatesBySource[$sourceKey])) {
                $candidatesBySource[$sourceKey] = $candidate;
                continue;
            }

            $existing = $candidatesBySource[$sourceKey];
            $replace = false;
            if ($candidate['score'] > $existing['score']) {
                $replace = true;
            } elseif (
                $candidate['score'] === $existing['score']
                && strcmp($candidate['updatedate'], $existing['updatedate']) > 0
            ) {
                $replace = true;
            }

            if ($replace) {
                $candidatesBySource[$sourceKey] = $candidate;
            }
        }

        $candidates = array_values($candidatesBySource);

        usort($candidates, static function (array $a, array $b): int {
            if ($a['score'] === $b['score']) {
                return strcmp($b['updatedate'], $a['updatedate']);
            }

            return $b['score'] <=> $a['score'];
        });

        // "Erweiterte Suche" (explizit abgeschickt per Enter/Button, siehe assets/
        // ai-search.js) ergaenzt die rein lexikalische Live-Suche oben um eine echte
        // Vektorsuche (dieselbe Retrieval-Pipeline wie der Chat, findSimilarContent()) -
        // findet dadurch auch thematisch verwandte, aber wortverschiedene Treffer, die
        // SQL-LIKE grundsaetzlich nie erreichen kann. Bewusst NICHT bei jedem
        // Tastendruck (Latenz/Kosten pro Embedding-Aufruf), nur bei explizitem Trigger.
        //
        // Bei aktivem Datumsfilter wird die Vektorsuche bewusst uebersprungen:
        // findSimilarContent() kennt keinen Datumsfilter und ihr Rueckgabeformat fuehrt
        // kein updatedate, ueber das man einen neu entstandenen Kandidaten nachtraeglich
        // pruefen koennte (anders als beim Typ-Filter oben, wo source_type im
        // Rueckgabeformat vorhanden ist) - ein rein per Vektor gefundener Treffer ausserhalb
        // des gewaehlten Zeitraums koennte sonst nicht ausgeschlossen werden.
        //
        // Ohne aufgeloestes Profil (z.B. reiner Shared-Pool-Kontext ohne Profil-Feature)
        // bleibt das bisherige Verhalten (aktiviert) unveraendert - der Schalter ist ein
        // EINSCHRAENKENDES Profil-Feature, kein neuer globaler Default.
        $extendedSearchAllowedByProfile = null === $profile || $profile->searchExtendedEnabled;
        if (true === ($input['extended'] ?? false) && null !== $aiService && null === $dateFrom && null === $dateTo && $extendedSearchAllowedByProfile) {
            try {
                $userEmbedding = $aiService->getEmbedding(QueryEmbedding::prepare($needle));
                $vectorContext = $this->findSimilarContent($userEmbedding, 20, $scope, null, $needle, $profile);
                $candidates = $this->fuseSearchResults($candidates, $vectorContext, $addon, $providerRegistry);
            } catch (\Throwable $e) {
                // Stiller Fallback: die Suche bleibt auch bei einem Provider-Ausfall
                // (falscher/fehlender API-Key, Netzwerkfehler, Timeout) vollstaendig
                // nutzbar und liefert dann einfach nur die bereits vorhandenen
                // Keyword-Treffer - "Suche braucht keinen Provider" gilt auch fuer die
                // erweiterte Suche, nur eben ohne deren Zusatznutzen. Der Fehler wird
                // trotzdem geloggt, damit ein dauerhaft kaputter Provider auffaellt.
                rex_logger::logException($e);
            }
        }

        // Filter-Zahlen aus genau der Trefferliste, die angezeigt wird (bewertet > 0, je Quelle einmal, inkl. der
        // Vektor-Treffer der erweiterten Suche) – erst danach den gewaehlten Typ/Bereich anwenden. Vorher zaehlten die
        // Filter jede passende Datenbankzeile (auch solche mit Score 0) und keine Vektor-Treffer: „(3)“ lieferte dann
        // 0 Treffer, „(2)“ dagegen 8.
        foreach ($candidates as $candidate) {
            $facets[$candidate['type']] = ($facets[$candidate['type']] ?? 0) + 1;
            $candidateLabel = (string) ($candidate['label'] ?? '');
            if ('' !== $candidateLabel) {
                $labelFacets[$candidateLabel] = ($labelFacets[$candidateLabel] ?? 0) + 1;
            }
        }
        if ($selectedTypes !== [] || $selectedLabels !== []) {
            $candidates = array_values(array_filter($candidates, static function (array $c) use ($selectedTypes, $selectedLabels): bool {
                return ($selectedTypes === [] || in_array($c['type'], $selectedTypes, true))
                    && ($selectedLabels === [] || in_array((string) ($c['label'] ?? ''), $selectedLabels, true));
            }));
        }

        // "Alle" (kein Bereich-Filter aktiv): ohne Durchmischung wuerde ein grosser Bereich
        // (z.B. eine umfangreiche allgemeine Sitemap) einen kleineren, thematisch aber
        // relevanten Bereich (z.B. "News") im Ranking komplett verdraengen koennen. Bei einem
        // expliziten Label-Filter ist die Kandidatenliste ohnehin schon auf die gewaehlten
        // Bereiche eingeschraenkt - dort bleibt die reine Score-Sortierung unveraendert.
        //
        // Offset-Handling: diversifyCandidatesByLabel() kennt kein "ueberspringe die
        // ersten N" - deshalb wird sie mit limit+offset aufgerufen (erzeugt den vollen,
        // deterministischen Kopf der durchmischten Sequenz) und danach erst per
        // array_slice() auf den angefragten Ausschnitt geschnitten. Kostet minimal CPU
        // (Kandidatenpool ist auf 300 Zeilen gedeckelt), ist dafuer garantiert
        // byte-identisch zu vorher fuer offset=0 (einziger Fall, den das bestehende
        // JS-Overlay je anfragt).
        $totalCount = count($candidates);
        $diversified = $selectedLabels === []
            ? $this->diversifyCandidatesByLabel($candidates, $limit + $offset)
            : array_slice($candidates, 0, $limit + $offset);
        $hits = array_slice($diversified, $offset, $limit);

        foreach ($hits as $index => $hit) {
            if (($hit['type'] ?? '') !== 'forcal_entry') {
                continue;
            }

            $nextSummary = $this->getForcalNextOccurrenceSummaryBySourceId((string) ($hit['source_id'] ?? ''), $this->hasForcalPastIntent($query));
            if ($nextSummary !== '') {
                $hits[$index]['snippet'] = $nextSummary;
            }
        }

        $filterItems = [];
        ksort($facets);
        foreach ($facets as $type => $count) {
            $filterItems[] = [
                'value' => $type,
                'label' => $this->getSourceTypeLabel($type),
                'count' => $count,
                'active' => $selectedTypes === [] || in_array($type, $selectedTypes, true),
            ];
        }

        $labelDescriptions = $this->buildSourceLabelDescriptions($profile);
        $labelItems = [];
        ksort($labelFacets);
        foreach ($labelFacets as $label => $count) {
            $labelItems[] = [
                'value' => $label,
                'label' => $label,
                'count' => $count,
                'active' => $selectedLabels === [] || in_array($label, $selectedLabels, true),
                'description' => $labelDescriptions[$label] ?? null,
            ];
        }

        // KI-Zusammenstellung ueber die "Alle"-Ansicht: NICHT mehr hier blockierend erzeugt (das
        // liess JEDE Suche auf einen vollen KI-Aufruf warten, bevor auch nur die Trefferliste
        // ankam - spuerbar langsamer, fuehlte sich nicht mehr wie Live-Suche an). Stattdessen nur
        // eine guenstige Eignungspruefung; ai-search.js zeigt die Treffer sofort und holt die
        // Zusammenstellung ueber einen separaten, asynchronen mode=search_summary-Folgeaufruf
        // nach - exakt dasselbe Muster wie shouldAskChat()/fetchChatAnswer() fuer erkannte Fragen.
        $summaryAvailable = $selectedLabels === []
            && $this->isSearchAiSummaryEnabled()
            && $this->countDistinctHitLabels($hits) >= 2;

        return [
            'mode' => 'search',
            'query' => $needle,
            'hits' => $hits,
            // Zaehlung der vollen, deduplizierten/gefilterten/fusionierten Kandidatenliste
            // VOR dem Offset/Limit-Schnitt - NICHT count($hits). Wird fuer
            // ceil(total / limit) auf der paginierten Seite gebraucht (siehe
            // searchPaginated()); das bestehende JS-Overlay ignoriert dieses Feld
            // einfach (liest nur bekannte Schluessel).
            'total' => $totalCount,
            'filters' => [
                'source_types' => $filterItems,
                // Nur befuellt, wenn mindestens ein Treffer aus einer benannten Sitemap-Gruppe
                // stammt (ChatProfile::$sitemapGroups) - sonst leer, kein zusaetzlicher, immer
                // leerer Filter-"Reiter" in der Such-UI.
                'labels' => $labelItems,
            ],
            'summary' => null,
            'summary_available' => $summaryAvailable,
        ];
    }

    /**
     * @param list<array<string, mixed>> $hits
     */
    private function countDistinctHitLabels(array $hits): int
    {
        $labels = [];
        foreach ($hits as $hit) {
            $labels[(string) ($hit['label'] ?? '')] = true;
        }

        return count($labels);
    }

    /**
     * Durchmischt score-sortierte Suchkandidaten nach source_label, damit ein grosser Bereich
     * (z.B. "Allgemein") einen kleineren (z.B. "News") in der "Alle"-Ansicht nicht komplett
     * verdraengt - reines Round-Robin ueber die Bereiche (inkl. eines "kein Label"-Eimers fuer
     * den Shared Pool), Reihenfolge INNERHALB eines Bereichs bleibt score-sortiert.
     *
     * @param list<array<string, mixed>> $candidates Bereits nach Score sortiert (siehe usort oben)
     * @return list<array<string, mixed>>
     */
    private function diversifyCandidatesByLabel(array $candidates, int $limit): array
    {
        if ($candidates === []) {
            return [];
        }

        $buckets = [];
        $bucketOrder = [];
        foreach ($candidates as $candidate) {
            $bucketKey = (string) ($candidate['label'] ?? '');
            if (!isset($buckets[$bucketKey])) {
                $buckets[$bucketKey] = [];
                $bucketOrder[] = $bucketKey;
            }
            $buckets[$bucketKey][] = $candidate;
        }

        // Nur EIN Bereich (oder nur der Shared Pool) vorhanden - Durchmischung haette keinen
        // Effekt ausser unnoetiger Komplexitaet, einfach die bestehende Score-Reihenfolge nutzen.
        if (count($bucketOrder) <= 1) {
            return array_slice($candidates, 0, $limit);
        }

        $hits = [];
        $cursor = array_fill_keys($bucketOrder, 0);
        while (count($hits) < $limit) {
            $addedAny = false;
            foreach ($bucketOrder as $bucketKey) {
                if (count($hits) >= $limit) {
                    break;
                }
                $position = $cursor[$bucketKey];
                if (!isset($buckets[$bucketKey][$position])) {
                    continue;
                }
                $hits[] = $buckets[$bucketKey][$position];
                $cursor[$bucketKey]++;
                $addedAny = true;
            }
            if (!$addedAny) {
                break;
            }
        }

        return $hits;
    }

    /**
     * Fusioniert die bereits sortierten Keyword-Kandidaten (search(), Score-basiert)
     * mit den Vektor-Kandidaten aus findSimilarContent() (Similarity-basiert) per
     * Reciprocal Rank Fusion (RRF) - gleiches Grundprinzip wie
     * Retrieval\HybridRrfRetrieval fuer den Chat-Pfad (dort SQL-seitig, hier PHP-seitig,
     * weil beide Listen bereits fertige, unabhaengig sortierte PHP-Arrays sind statt
     * zweier SQL-Rankings in derselben Query). $k=60 wie im Chat-Pfad (siehe
     * HybridRrfRetrieval::getRrfK()). Ein Treffer, der nur in einer der beiden Listen
     * vorkommt, bekommt fuer die fehlende Liste keinen Straf-Score (0 statt eines
     * Abzugs) - konsistent mit demselben Prinzip dort.
     *
     * @param list<array<string, mixed>> $keywordCandidates bereits im finalen $candidate-Format (siehe search())
     * @param array<int, array{content: string, url: string, title: string, similarity: float, source_type: string, source_id: string, image_url?: ?string}> $vectorContext Rueckgabeformat von findSimilarContent()
     * @param list<string> $selectedTypes aktiver Typ-Filter (leer = kein Filter) - findSimilarContent() durchsucht
     *        immer den GESAMTEN Index ohne Ruecksicht auf diesen Filter, ein rein per Vektor gefundener Treffer
     *        eines abgewaehlten Typs darf die gefilterte Trefferliste/den total-Zaehler trotzdem nicht wieder
     *        auffuellen - deshalb wird der Filter hier erneut angewendet, bevor ein NEUER Kandidat entsteht
     *        (ein bereits vorhandener Keyword-Treffer wurde weiter oben in search() schon gefiltert).
     * @return list<array<string, mixed>> im selben $candidate-Format wie $keywordCandidates, neu sortiert nach fusioniertem Score
     */
    private function fuseSearchResults(array $keywordCandidates, array $vectorContext, rex_addon_interface $addon, ContentProviderRegistry $providerRegistry, array $selectedTypes = []): array
    {
        if ($vectorContext === []) {
            return $keywordCandidates;
        }

        $k = 60;
        $fusedScoresBySourceKey = [];
        $candidatesBySourceKey = [];

        foreach ($keywordCandidates as $rankIndex => $candidate) {
            $sourceKey = (string) $candidate['type'] . '|' . (string) $candidate['source_id'];
            $fusedScoresBySourceKey[$sourceKey] = ($fusedScoresBySourceKey[$sourceKey] ?? 0.0) + 1.0 / ($k + $rankIndex + 1);
            $candidatesBySourceKey[$sourceKey] = $candidate;
        }

        foreach (array_values($vectorContext) as $rankIndex => $vectorHit) {
            $sourceType = $vectorHit['source_type'];
            $sourceId = $vectorHit['source_id'];
            $sourceKey = $sourceType . '|' . $sourceId;

            // Bereits als Keyword-Treffer vorhanden - dessen Anzeige-Daten (Snippet mit
            // Original-Wort-Highlighting etc.) bleiben massgeblich, nur der Score aendert
            // sich durch die Fusion unten. Nur ein rein per Vektor gefundener Treffer
            // braucht ein neues, aus dem Vektor-Kontext gebautes Anzeige-Candidate - und nur
            // dafuer greift der Typ-Filter ueberhaupt (ein bereits vorhandener Keyword-Treffer
            // hat den Filter im Hauptloop von search() schon durchlaufen).
            if (isset($candidatesBySourceKey[$sourceKey])) {
                $fusedScoresBySourceKey[$sourceKey] = ($fusedScoresBySourceKey[$sourceKey] ?? 0.0) + 1.0 / ($k + $rankIndex + 1);
                continue;
            }

            if ($selectedTypes !== [] && !in_array($sourceType, $selectedTypes, true)) {
                continue;
            }

            $fusedScoresBySourceKey[$sourceKey] = ($fusedScoresBySourceKey[$sourceKey] ?? 0.0) + 1.0 / ($k + $rankIndex + 1);

            $title = trim($vectorHit['title']);
            $url = trim($vectorHit['url']);
            $content = $vectorHit['content'];

            $iconSvg = $providerRegistry->getSearchIconSvgForSourceType($addon, $sourceType);
            if (trim($iconSvg) === '') {
                $iconSvg = $this->getDefaultSourceTypeIconSvg($sourceType);
            }

            $candidatesBySourceKey[$sourceKey] = [
                'id' => $sourceId,
                'type' => $sourceType,
                'type_label' => $this->getSourceTypeLabel($sourceType),
                'icon_svg' => $iconSvg,
                'title' => '' !== $title ? $title : 'Ohne Titel',
                'url' => $url,
                // Kein Keyword-Match vorhanden, dessen Fundstelle man hervorheben koennte -
                // ein reiner Textausschnitt vom Seitenanfang ist hier ehrlicher als ein
                // Highlighting, das an einer zufaelligen Stelle landen wuerde.
                'snippet' => $this->createSnippet($content, '', []),
                'updatedate' => '',
                'score' => 0.0,
                'source_id' => $sourceId,
                // findSimilarContent()s eigener Rueckgabetyp fuehrt source_label nicht -
                // ein rein per Vektor gefundener Treffer erscheint daher ohne
                // Bereichs-Label (kein Informationsverlust gegenueber dem, was hier
                // ueberhaupt verfuegbar ist).
                'label' => null,
                'image_url' => isset($vectorHit['image_url']) && '' !== trim((string) $vectorHit['image_url']) ? (string) $vectorHit['image_url'] : null,
            ];
        }

        $fused = array_values($candidatesBySourceKey);
        usort($fused, static function (array $a, array $b) use ($fusedScoresBySourceKey): int {
            $keyA = (string) $a['type'] . '|' . (string) $a['source_id'];
            $keyB = (string) $b['type'] . '|' . (string) $b['source_id'];

            return ($fusedScoresBySourceKey[$keyB] ?? 0.0) <=> ($fusedScoresBySourceKey[$keyA] ?? 0.0);
        });

        return $fused;
    }

    private function isSearchAiSummaryEnabled(): bool
    {
        $raw = rex_addon::get('ai_chat')->getConfig('search_ai_summary_enabled', null);

        if (is_string($raw)) {
            return trim($raw) === '1';
        }

        return false;
    }

    /**
     * Kurze KI-generierte Zusammenstellung der relevantesten Punkte je Bereich, oberhalb der
     * regulaeren Trefferliste angezeigt (siehe assets/ai-search.js). Bewusst best-effort: ein
     * Fehler hier darf die eigentliche (bereits fertige) Suche nicht scheitern lassen.
     *
     * @param list<array<string, mixed>> $hits
     */
    private function buildSearchSummary(string $query, array $hits, AiServiceInterface $aiService): ?string
    {
        if ($hits === []) {
            return null;
        }

        $labelsPresent = [];
        foreach ($hits as $hit) {
            $labelsPresent[(string) ($hit['label'] ?? '')] = true;
        }

        // Nur bei tatsaechlich mehreren Bereichen unter den Treffern sinnvoll - sonst fasst die
        // Zusammenstellung nur einen einzelnen Bereich zusammen, was die Trefferliste bereits
        // leistet.
        if (count($labelsPresent) < 2) {
            return null;
        }

        $context = [];
        foreach (array_slice($hits, 0, 8) as $hit) {
            $label = (string) ($hit['label'] ?? '');
            $context[] = [
                'content' => trim((string) ($hit['title'] ?? '') . ': ' . (string) ($hit['snippet'] ?? '')),
                'url' => (string) ($hit['url'] ?? ''),
                'title' => (string) ($hit['title'] ?? ''),
                'source_label' => '' !== $label ? $label : null,
            ];
        }

        $prompt = 'Fasse in maximal 3-4 kurzen Saetzen zusammen, was zur Suchanfrage "' . $query . '" in den verschiedenen Bereichen zu finden ist. '
            . 'Nenne dabei erkennbar den jeweiligen Bereich (z.B. "In Allgemein ...", "Unter News ..."). Keine Einleitung, keine Liste, reiner Fliesstext.';

        try {
            $summary = trim($aiService->generateAnswer($prompt, $context, 'frontend'));
        } catch (\Exception $e) {
            rex_logger::logException($e);

            return null;
        }

        if ('' === $summary) {
            return null;
        }

        // Wie 'answer' bei mode=chat bereits fertig zu sicherem HTML gerendert (siehe
        // process()/$answerHtml) - ai-search.js setzt beides gleichermassen direkt per
        // innerHTML, ohne selbst nochmal zu escapen.
        return $this->parseMarkdown($this->normalizeAnswerMarkdown($summary));
    }

    private function getDefaultSourceTypeIconSvg(string $sourceType): string
    {
        $sourceType = trim($sourceType);

        if ($sourceType === 'article' || $sourceType === 'sitemap_url') {
            return '<svg viewBox="0 0 24 24" focusable="false" aria-hidden="true"><path d="M5 3a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h10.5a2 2 0 0 0 1.414-.586l3.5-3.5A2 2 0 0 0 21 15.5V5a2 2 0 0 0-2-2H5Zm0 2h14v10h-3.5a1.5 1.5 0 0 0-1.5 1.5V20H5V5Zm2 3h8a1 1 0 1 1 0 2H7a1 1 0 1 1 0-2Zm0 4h8a1 1 0 1 1 0 2H7a1 1 0 1 1 0-2Z"/></svg>';
        }

        if ($sourceType === 'forcal_entry') {
            return '<svg viewBox="0 0 24 24" focusable="false" aria-hidden="true"><path d="M7 2a1 1 0 0 1 1 1v1h8V3a1 1 0 1 1 2 0v1h1a3 3 0 0 1 3 3v12a3 3 0 0 1-3 3H5a3 3 0 0 1-3-3V7a3 3 0 0 1 3-3h1V3a1 1 0 0 1 1-1Zm13 8H4v9a1 1 0 0 0 1 1h14a1 1 0 0 0 1-1v-9ZM5 6a1 1 0 0 0-1 1v1h16V7a1 1 0 0 0-1-1H5Z"/></svg>';
        }

        return '';
    }

    /**
     * @param array<string, mixed> $input
     * @return list<string>
     */
    private function extractSourceTypes(array $input): array
    {
        $fromRoot = $input['source_types'] ?? null;
        $fromFilters = is_array($input['filters'] ?? null) ? (($input['filters'])['source_types'] ?? null) : null;
        $raw = is_array($fromRoot) ? $fromRoot : (is_array($fromFilters) ? $fromFilters : []);

        $types = [];
        foreach ($raw as $item) {
            if (is_string($item) && trim($item) !== '') {
                $types[] = trim($item);
            }
        }

        /** @var list<string> $unique */
        $unique = array_values(array_unique($types));

        return $unique;
    }

    /**
     * @param array<string, mixed> $input
     * @return list<string>
     */
    private function extractSourceLabels(array $input): array
    {
        $fromRoot = $input['source_labels'] ?? null;
        $fromFilters = is_array($input['filters'] ?? null) ? (($input['filters'])['labels'] ?? null) : null;
        $raw = is_array($fromRoot) ? $fromRoot : (is_array($fromFilters) ? $fromFilters : []);

        $labels = [];
        foreach ($raw as $item) {
            if (is_string($item) && trim($item) !== '') {
                $labels[] = trim($item);
            }
        }

        /** @var list<string> $unique */
        $unique = array_values(array_unique($labels));

        return $unique;
    }

    /**
     * Liest date_from/date_to aus dem Suche-Input (nur von der paginierten Suchseite
     * gesetzt, siehe install/module/output.php). Ungueltige/unparsebare Daten werden
     * ignoriert statt einen Fehler zu werfen - eine manipulierte/kaputte URL soll die
     * Suche nicht zum Scheitern bringen, sondern einfach ohne diesen Filter weiterlaufen.
     *
     * @param array<string, mixed> $input
     * @return array{0: ?string, 1: ?string} [from, to], je im Format YYYY-MM-DD oder null
     */
    private function extractDateRange(array $input): array
    {
        $normalize = static function ($raw): ?string {
            if (!is_string($raw) || '' === trim($raw)) {
                return null;
            }

            $timestamp = strtotime(trim($raw));
            if (false === $timestamp) {
                return null;
            }

            return date('Y-m-d', $timestamp);
        };

        $from = $normalize($input['date_from'] ?? null);
        $to = $normalize($input['date_to'] ?? null);

        // Ein vertauschtes Paar (von > bis) wuerde eine WHERE-Klausel erzeugen, die nie
        // etwas trifft - lieber beide verwerfen als eine grundlos leere Trefferliste.
        if (null !== $from && null !== $to && $from > $to) {
            return [null, null];
        }

        return [$from, $to];
    }

    /**
     * @param list<string>|list<array{original: string, stem: ?string, stem_alt?: ?string}> $terms
     */
    private function scoreSearchHit(string $needle, string $title, string $content, string $url, array $terms = []): float
    {
        $queryLower = mb_strtolower(trim((string) $needle));
        $queryLower = preg_replace('/[\?\!\.,;:\(\)\[\]{}]+$/u', '', $queryLower) ?? $queryLower;
        $titleLower = mb_strtolower($title);
        $contentLower = mb_strtolower($content);
        $urlLower = mb_strtolower($url);

        $score = 0.0;
        if ($queryLower !== '' && str_contains($titleLower, $queryLower)) {
            $score += 8.0;
        }
        if ($queryLower !== '' && str_contains($urlLower, $queryLower)) {
            $score += 4.0;
        }
        if ($queryLower !== '' && str_contains($contentLower, $queryLower)) {
            $score += 2.0;
        }

        // $terms kommt entweder aus extractStemmedSearchTerms() (Live-Suche, jeder
        // Eintrag traegt Original+Stamm) oder ist eine reine list<string> (Aufrufer
        // ohne Stemming-Kontext) - beide Formen auf dieselbe interne Struktur normalisieren.
        $queryParts = [];
        foreach ($terms as $part) {
            if (is_array($part)) {
                $queryParts[] = ['original' => (string) $part['original'], 'stem' => null !== $part['stem'] ? (string) $part['stem'] : null, 'stem_alt' => isset($part['stem_alt']) ? (string) $part['stem_alt'] : null];
            } else {
                $queryParts[] = ['original' => (string) $part, 'stem' => null, 'stem_alt' => null];
            }
        }
        if ($queryParts === []) {
            $split = preg_split('/\s+/', $queryLower, -1, PREG_SPLIT_NO_EMPTY);
            foreach ((is_array($split) ? $split : []) as $part) {
                $queryParts[] = ['original' => (string) $part, 'stem' => null, 'stem_alt' => null];
            }
        }

        $tokenMatches = 0;
        foreach ($queryParts as $part) {
            $term = mb_strtolower(trim($part['original']));
            $stem = null !== $part['stem'] ? mb_strtolower(trim($part['stem'])) : null;
            $stemAlt = null !== ($part['stem_alt'] ?? null) ? mb_strtolower(trim((string) $part['stem_alt'])) : null;
            $stemIn = static fn (string $haystack): bool => (null !== $stem && str_contains($haystack, $stem)) || (null !== $stemAlt && str_contains($haystack, $stemAlt));
            if ($term === '') {
                continue;
            }

            // Ein Treffer auf dem Original zaehlt voll; ein Treffer NUR auf dem Stamm
            // (Original selbst kommt nicht vor) zaehlt reduziert (60%), damit z.B.
            // "Pumpen" weiterhin Seiten mit dem exakten Wort "Pumpen" vor bloss
            // stamm-verwandten Seiten rankt - Stemming soll zusaetzliche Treffer
            // erschliessen, nicht bestehende exakte Treffer verdraengen.
            $titleHit = str_contains($titleLower, $term) ? 1.0 : ($stemIn($titleLower) ? 0.6 : 0.0);
            $contentHit = str_contains($contentLower, $term) ? 1.0 : ($stemIn($contentLower) ? 0.6 : 0.0);
            $urlHit = str_contains($urlLower, $term) ? 1.0 : ($stemIn($urlLower) ? 0.6 : 0.0);

            if ($titleHit > 0.0) {
                $score += 1.5 * $titleHit;
                $tokenMatches++;
            }
            if ($contentHit > 0.0) {
                $score += 0.5 * $contentHit;
                $tokenMatches++;
            }
            if ($urlHit > 0.0) {
                $score += 0.8 * $urlHit;
                $tokenMatches++;
            }
        }

        if ($queryParts !== [] && $tokenMatches > 0) {
            $coverage = $tokenMatches / count($queryParts);
            $score += min(3.0, $coverage * 3.0);
        }

        if ($queryLower !== '' && str_contains($titleLower, $queryLower) && preg_match('/\s/u', $queryLower) === 1) {
            $score += 1.0;
        }

        return $score;
    }

    /**
     * @return list<string>
     */
    private function extractSearchTerms(string $needle): array
    {
        $parts = preg_split('/[^\p{L}\p{N}]+/u', mb_strtolower($needle));
        if (!is_array($parts)) {
            return [];
        }

        $stopwords = $this->getGermanStopwords();
        $terms = [];
        foreach ($parts as $part) {
            $term = trim($part);
            if ($term === '' || mb_strlen($term) <= 3) {
                continue;
            }
            if (in_array($term, $stopwords, true)) {
                continue;
            }

            $terms[] = $term;
        }

        /** @var list<string> $unique */
        $unique = array_values(array_unique($terms));

        return $unique;
    }

    /**
     * Wie extractSearchTerms(), aber jeder Term traegt zusaetzlich seinen deutschen
     * Wortstamm (wamania/php-stemmer, Snowball-"german"-Algorithmus) - NUR fuer die
     * Live-Suche (search()) gedacht, deshalb eine eigene Methode statt
     * extractSearchTerms() selbst zu aendern (das haette Chat-Retrieval-Fallbacks wie
     * ensureKeywordMatchedContext() unbeabsichtigt mitbetroffen, die weiterhin die
     * reine, ungestemmte Form nutzen sollen).
     *
     * Ohne Stemming faende "Waermepumpen" nie eine nur als "Waermepumpe" indexierte
     * Seite - reines SQL-LIKE kennt keine Flexionsformen. Der Stamm wird nur zur
     * Anfragezeit gebildet (kein Reindex/Schema-Aenderung noetig) und nur dann als
     * zusaetzlicher Suchbegriff verwendet, wenn er sich vom Original unterscheidet UND
     * mindestens 4 Zeichen lang ist (kuerzere Staemme treffen zu unspezifisch, z.B.
     * wuerde ein 2-3-Zeichen-Stamm quer durch den halben Index matchen).
     *
     * @return list<array{original: string, stem: ?string, stem_alt?: ?string}> stem ist null, wenn
     *         Original und Stamm identisch sind ODER der Stamm zu kurz waere - der
     *         Aufrufer soll dann NUR das Original verwenden, keine doppelte Klausel.
     */
    private function extractStemmedSearchTerms(string $needle): array
    {
        $terms = $this->extractSearchTerms($needle);
        if ($terms === []) {
            return [];
        }

        $stemmer = \Wamania\Snowball\StemmerFactory::create('de');

        $result = [];
        foreach ($terms as $term) {
            $stem = null;
            $stemAlt = null;
            try {
                $candidateStem = $stemmer->stem($term);
                if ($candidateStem !== $term && mb_strlen($candidateStem, 'UTF-8') >= 4) {
                    // Der Snowball-Stemmer schreibt ß als ss und ä/ö/ü als a/o/u ("Fußballvereine" ->
                    // "fussballverein") - im Inhalt steht aber "Fußballverein". Stamm deshalb in der
                    // Schreibweise des Suchbegriffs verwenden, den Snowball-Stamm zusaetzlich (findet
                    // "Haus" zu "Häuser" und Adressen wie /fussballvereine/).
                    $restored = self::restoreStemSpelling($term, $candidateStem);
                    if (null === $restored) {
                        $stem = $candidateStem;
                    } elseif ($restored === $term) {
                        // nur die Schreibweise geaendert (Fußball -> fussball): hilft nur bei Adressen
                        $stemAlt = $candidateStem;
                    } else {
                        $stem = mb_strlen($restored, 'UTF-8') >= 4 ? $restored : null;
                        $stemAlt = $restored !== $candidateStem ? $candidateStem : null;
                    }
                }
            } catch (\Throwable $e) {
                // Stemmer wirft laut eigener Schnittstelle theoretisch eine Exception -
                // ein einzelnes unstembares Wort darf die gesamte Suche nicht abbrechen,
                // sie laeuft dann fuer diesen Term einfach ungestemmt weiter (identisch
                // zum bisherigen Verhalten vor diesem Feature).
                rex_logger::logException($e);
            }

            $result[] = ['original' => $term, 'stem' => $stem, 'stem_alt' => $stemAlt];
        }

        return $result;
    }

    /**
     * Snowball-Stamm in der Schreibweise des Suchbegriffs: laengster Anfang des Begriffs, der normalisiert
     * (ä/ö/ü -> a/o/u, ß -> ss) dem Stamm entspricht. null, wenn der Stamm kein solcher Anfang ist.
     */
    private static function restoreStemSpelling(string $term, string $stem): ?string
    {
        $map = ['ä' => 'a', 'ö' => 'o', 'ü' => 'u', 'ß' => 'ss'];
        $chars = mb_str_split($term, 1, 'UTF-8');
        $normalized = '';
        foreach ($chars as $i => $char) {
            $normalized .= $map[$char] ?? $char;
            if ($normalized === $stem) {
                return implode('', array_slice($chars, 0, $i + 1));
            }
            if (strlen($normalized) > strlen($stem)) {
                // Stamm endet mitten in "ss" eines ß: das ß gehoert noch zum Stamm
                return str_starts_with($normalized, $stem) && 'ß' === $char ? implode('', array_slice($chars, 0, $i + 1)) : null;
            }
        }

        return null;
    }

    /**
     * IndexerService::processSitemapUrl() speichert Titel/URL als vorangestellte
     * Metadaten-Zeile direkt im "content"-Feld ("Seitentitel: ... URL: ...\n"), damit
     * das Embedding den Seitenkontext kennt. Fuer die Such-Snippet-Anzeige ist das nur
     * Rauschen: Titel und URL werden dort ohnehin schon separat angezeigt (Ueberschrift/
     * Link), und ohne diesen Abzug wuerde z.B. ein Treffer fuer den eigenen Domainnamen
     * quer durch fast jede Seite im URL-Anteil markiert (siehe Bugreport: "klxm" in
     * "klxm.de" auf jedem einzelnen Treffer hervorgehoben).
     */
    private function stripIndexMetadataPrefix(string $content): string
    {
        return preg_replace('/^(?:Seitentitel:.*?\.\s+)?URL:\s*\S+\s*\n/u', '', $content, 1) ?? $content;
    }

    /**
     * Entfernt Schema+Host aus einer URL, behaelt nur Pfad/Query/Fragment. Auf einer
     * Ein-Domain-Site enthaelt JEDE indexierte URL denselben Host (z.B. "klxm.de") - als
     * Rohtext fuer einen Wortabgleich (siehe collectDisplaySources()) macht das jeden
     * Treffer trivial "relevant", sobald die Anfrage den eigenen Domain-/Firmennamen
     * enthaelt, unabhaengig vom tatsaechlichen Seiteninhalt (realer Fall: eine Frage nach
     * Kontakt/Anfahrt bekam u.a. zwei themenfremde Links, weil "klxm" durch den Host in
     * jeder einzelnen URL steckte). Der Pfad bleibt bewusst erhalten - ein Treffer wie
     * "/agentur/referenzen/" auf ein gesuchtes Wort "referenzen" ist weiterhin ein
     * sinnvolles Signal.
     */
    private function stripUrlHost(string $url): string
    {
        $path = parse_url($url, PHP_URL_PATH);
        $query = parse_url($url, PHP_URL_QUERY);
        $fragment = parse_url($url, PHP_URL_FRAGMENT);

        if (null === $path && null === $query && null === $fragment) {
            return $url;
        }

        $result = (string) $path;
        if (null !== $query && '' !== $query) {
            $result .= '?' . $query;
        }
        if (null !== $fragment && '' !== $fragment) {
            $result .= '#' . $fragment;
        }

        return $result;
    }

    /**
     * @param list<string> $terms
     */
    private function createSnippet(string $content, string $needle, array $terms = []): string
    {
        $content = $this->stripIndexMetadataPrefix($content);
        $plain = trim(preg_replace('/\s+/', ' ', strip_tags($content)) ?? '');
        if ($plain === '') {
            return '';
        }

        $searchTerms = $terms;
        if ($searchTerms === []) {
            $searchTerms = $this->extractSearchTerms($needle);
        }
        if ($searchTerms === [] && trim($needle) !== '') {
            $searchTerms = [trim($needle)];
        }

        if ($this->isMultiContextSnippetEnabled()) {
            $multi = $this->createMultiContextSnippet($plain, $searchTerms);
            if ($multi !== '') {
                return $multi;
            }
        }

        $needleLower = mb_strtolower($needle);
        $plainLower = mb_strtolower($plain);
        $position = mb_stripos($plainLower, $needleLower);

        if ($position === false) {
            return $this->highlightSnippetSegment(mb_substr($plain, 0, 180), $searchTerms);
        }

        $start = max(0, (int) $position - 70);
        $snippet = $this->highlightSnippetSegment(mb_substr($plain, $start, 220), $searchTerms);

        if ($start > 0) {
            $snippet = '... ' . $snippet;
        }

        return $snippet;
    }

    /**
     * @param list<string> $terms
     */
    private function createMultiContextSnippet(string $plain, array $terms): string
    {
        $contexts = [];
        $seen = [];

        foreach ($terms as $term) {
            $term = trim((string) $term);
            if ($term === '') {
                continue;
            }

            $position = mb_stripos(mb_strtolower($plain), mb_strtolower($term));
            if ($position === false) {
                continue;
            }

            $start = max(0, (int) $position - 45);
            $chunkText = mb_substr($plain, $start, 140);

            $key = mb_strtolower($chunkText);
            if (isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;

            $chunk = $this->highlightSnippetSegment($chunkText, $terms);
            if ($start > 0) {
                $chunk = '... ' . $chunk;
            }
            $contexts[] = $chunk;

            if (count($contexts) >= 3) {
                break;
            }
        }

        if ($contexts === []) {
            return '';
        }

        return implode(' | ', $contexts);
    }

    /**
     * Escaped den rohen Text-Abschnitt fuer die HTML-Ausgabe und umschliesst dabei
     * jedes Vorkommen eines der $terms mit <mark>...</mark> (case-insensitive,
     * ueberlappende Treffer werden nur einmal markiert). <mark> ist das einzige Tag,
     * das hier je erzeugt wird - alles andere laeuft durch htmlspecialchars(), damit
     * der Client das Ergebnis gefahrlos per innerHTML einsetzen kann (siehe
     * assets/ai-search.js) statt es wie bisher als reinen Text zu behandeln.
     *
     * @param list<string> $terms
     */
    private function highlightSnippetSegment(string $text, array $terms): string
    {
        if ('' === $text) {
            return '';
        }

        $textLower = mb_strtolower($text);
        $textLength = mb_strlen($text);

        /** @var list<array{0: int, 1: int}> $ranges */
        $ranges = [];
        foreach ($terms as $term) {
            $term = trim((string) $term);
            if ('' === $term) {
                continue;
            }

            $termLength = mb_strlen($term);
            $termLower = mb_strtolower($term);
            $offset = 0;
            while ($offset < $textLength) {
                $position = mb_stripos($textLower, $termLower, $offset);
                if (false === $position) {
                    break;
                }
                $ranges[] = [$position, $termLength];
                $offset = $position + $termLength;
            }
        }

        if ([] === $ranges) {
            return htmlspecialchars($text, ENT_QUOTES, 'UTF-8');
        }

        usort($ranges, static fn (array $a, array $b): int => $a[0] <=> $b[0]);

        $html = '';
        $cursor = 0;
        foreach ($ranges as [$start, $length]) {
            if ($start < $cursor) {
                // Ueberlappt einen bereits markierten Bereich - überspringen.
                continue;
            }

            $html .= htmlspecialchars(mb_substr($text, $cursor, $start - $cursor), ENT_QUOTES, 'UTF-8');
            $html .= '<mark>' . htmlspecialchars(mb_substr($text, $start, $length), ENT_QUOTES, 'UTF-8') . '</mark>';
            $cursor = $start + $length;
        }
        $html .= htmlspecialchars(mb_substr($text, $cursor), ENT_QUOTES, 'UTF-8');

        return $html;
    }

    private function isMultiContextSnippetEnabled(): bool
    {
        $raw = rex_addon::get('ai_chat')->getConfig('search_multi_context_snippets', null);

        if (is_int($raw)) {
            return $raw === 1;
        }

        if (is_string($raw)) {
            $normalized = trim($raw);

            return $normalized === '1' || $normalized === '|1|';
        }

        return $raw === true;
    }

    private function getSourceTypeLabel(string $sourceType): string
    {
        $addon = rex_addon::get('ai_chat');
        $registry = new ContentProviderRegistry();

        $labels = $registry->getSourceTypeLabels($addon);
        if (isset($labels[$sourceType]) && $labels[$sourceType] !== '') {
            return $labels[$sourceType];
        }

        $labels = $this->getSourceTypeLabels();

        if (isset($labels[$sourceType]) && $labels[$sourceType] !== '') {
            return $labels[$sourceType];
        }

        return $sourceType;
    }

    /**
     * @return array<string, string>
     */
    private function getSourceTypeLabels(): array
    {
        $defaults = [
            'sitemap_url' => 'Seiten',
            'article' => 'Artikel der Website',
            'forcal_entry' => 'Termine',
        ];

        $providerLabels = (new ContentProviderRegistry())->getSourceTypeLabels(rex_addon::get('ai_chat'));
        if ($providerLabels !== []) {
            $defaults = array_merge($defaults, $providerLabels);
        }

        $raw = (string) rex_addon::get('ai_chat')->getConfig('search_source_type_labels', '');
        if (trim($raw) === '') {
            return $defaults;
        }

        $lines = preg_split('/\r\n|\r|\n/', $raw);
        if (!is_array($lines)) {
            return $defaults;
        }

        $labels = $defaults;
        foreach ($lines as $line) {
            $entry = trim($line);
            if ($entry === '' || str_starts_with($entry, '#')) {
                continue;
            }

            $parts = explode('=', $entry, 2);
            if (count($parts) !== 2) {
                continue;
            }

            $key = trim($parts[0]);
            $value = trim($parts[1]);

            if ($key === '' || $value === '') {
                continue;
            }

            $labels[$key] = $value;
        }

        return $labels;
    }

    /**
     * @param array<int, array<string, mixed>> $context
     */
    private function getProviderInstructionsForContext(array $context): string
    {
        $sourceTypes = [];
        foreach ($context as $item) {
            $sourceType = trim((string) ($item['source_type'] ?? ''));
            if ($sourceType !== '') {
                $sourceTypes[] = $sourceType;
            }
        }

        if ($sourceTypes === []) {
            return '';
        }

        /** @var list<string> $sourceTypes */
        $sourceTypes = array_values(array_unique($sourceTypes));

        $registry = new ContentProviderRegistry();
        $instructions = $registry->getPromptInstructionsForSourceTypes(rex_addon::get('ai_chat'), $sourceTypes);
        if ($instructions === []) {
            return '';
        }

        $lines = [];
        foreach ($instructions as $instruction) {
            $lines[] = '- ' . $instruction;
        }

        return implode("\n", $lines);
    }

    private function isForcalHybridEnabled(): bool
    {
        if (!rex_addon::exists('forcal')) {
            return false;
        }

        if (!rex_addon::get('forcal')->isAvailable()) {
            return false;
        }

        $configured = rex_addon::get('ai_chat')->getConfig('index_content_providers');

        $enabledKeys = [];
        if (is_array($configured)) {
            $enabledKeys = array_values(array_filter(array_map('strval', $configured)));
        } elseif (is_string($configured) && trim($configured) !== '') {
            if (str_contains($configured, '|')) {
                $enabledKeys = array_values(array_filter(explode('|', $configured)));
            } else {
                $parts = preg_split('/[\s,]+/', $configured);
                $enabledKeys = array_values(array_filter(array_map('strval', is_array($parts) ? $parts : [])));
            }
        }

        return in_array('forcal', $enabledKeys, true);
    }

    private function getForcalNextOccurrenceSummaryBySourceId(string $sourceId, bool $wantPast = false): string
    {
        $entryId = (int) preg_replace('/[^0-9].*$/', '', $sourceId);
        if ($entryId <= 0) {
            return '';
        }

        return $this->getForcalOccurrencesSummary($entryId, 3, $wantPast);
    }

    /**
     * Erkennt, ob die Nutzerfrage nach einem VERGANGENEN Termin fragt (z.B. "wann WAR das
     * LETZTE Turnier", "welcher Termin fand ZULETZT statt"), statt nach dem nächsten/kommenden
     * (Standardfall). Ohne diese Unterscheidung wurde bisher IMMER der nächste zukünftige Termin
     * genannt, selbst wenn explizit nach der Vergangenheit gefragt wurde.
     */
    private function hasForcalPastIntent(string $message): bool
    {
        $query = mb_strtolower(trim($message));
        if ($query === '') {
            return false;
        }

        $pastKeywords = [
            'letzte', 'letzter', 'letztes', 'letzten',
            'zuletzt', 'vergangen', 'vergangene', 'vergangener', 'vergangenheit',
            'bisherige', 'bisherigen', 'vorherige', 'vorherigen',
            'fand statt', 'stattgefunden', 'gab es', 'war das', 'war der', 'war die',
        ];

        foreach ($pastKeywords as $keyword) {
            if (preg_match('/\s/u', $keyword) === 1) {
                if (str_contains($query, $keyword)) {
                    return true;
                }
                continue;
            }

            if (preg_match('/\b' . preg_quote($keyword, '/') . '\b/u', $query) === 1) {
                return true;
            }
        }

        return false;
    }

    private function getForcalOccurrencesSummary(int $entryId, int $maxItems = 3, bool $wantPast = false): string
    {
        if (!$this->isForcalHybridEnabled()) {
            return '';
        }

        $maxItems = max(1, min($maxItems, 10));

        $factoryClass = 'forCal\\Factory\\forCalEventsFactory';
        if (!class_exists($factoryClass)) {
            return '';
        }

        try {
            /** @var mixed $factory */
            $factory = $factoryClass::create();
            if (is_object($factory) && method_exists($factory, 'withUserPermissions')) {
                $factory = $factory->withUserPermissions(false);
            }

            if (!is_object($factory) || !method_exists($factory, 'getEntryById')) {
                return '';
            }

            /** @var mixed $entry */
            $entry = $factory->getEntryById($entryId);
            if (!is_array($entry) || $entry === []) {
                return '';
            }

            $occurrences = $this->extractForcalOccurrences($entry, $maxItems, $wantPast);
            $singleLabel = $wantPast ? 'Letzter bekannter Termin: ' : 'Nächster Termin: ';
            $listLabel = $wantPast ? 'Letzte Termine: ' : 'Nächste Termine: ';

            if ($occurrences === []) {
                $fallbackStart = trim((string) ($entry['entry_start_date'] ?? ($entry['start_date'] ?? '')));
                $fallbackEnd = trim((string) ($entry['entry_end_date'] ?? ($entry['end_date'] ?? '')));
                $fallbackTs = $fallbackStart !== '' ? strtotime($fallbackStart) : false;

                // Nur als Fallback nutzen, wenn dieses einzelne bekannte Datum tatsächlich zur
                // gefragten Richtung (Vergangenheit/Zukunft) passt - sonst lieber "keine Angabe"
                // statt ein zukünftiges Datum fälschlich als "letzter Termin" zu präsentieren.
                if ($fallbackTs === false) {
                    return '';
                }
                if ($wantPast && $fallbackTs >= time()) {
                    return '';
                }
                if (!$wantPast && $fallbackTs < time()) {
                    return '';
                }

                $formatted = $this->formatForcalDateRange($fallbackStart, $fallbackEnd);
                if ($formatted === '') {
                    return '';
                }

                return $singleLabel . $formatted . '.';
            }

            if (count($occurrences) === 1) {
                return $singleLabel . $occurrences[0] . '.';
            }

            $list = [];
            foreach ($occurrences as $i => $occurrence) {
                $list[] = ($i + 1) . ') ' . $occurrence;
            }

            return $listLabel . implode(' | ', $list) . '.';
        } catch (\Throwable $e) {
            return '';
        }
    }

    /**
     * @param array<string, mixed> $entry
     * @return list<string>
     */
    private function extractForcalOccurrences(array $entry, int $maxItems, bool $wantPast = false): array
    {
        $maxItems = max(1, min($maxItems, 10));
        $found = [];
        $nowTs = time();

        if (isset($entry['dates']) && is_array($entry['dates'])) {
            foreach ($entry['dates'] as $occurrence) {
                if (!is_array($occurrence)) {
                    continue;
                }

                $start = trim((string) ($occurrence['entry_start_date'] ?? ''));
                if ($start === '') {
                    $start = trim((string) ($occurrence['start_date'] ?? ''));
                }
                if ($start === '') {
                    continue;
                }

                $startTs = strtotime($start);
                if ($startTs === false) {
                    continue;
                }
                if ($wantPast ? $startTs >= $nowTs : $startTs < $nowTs) {
                    continue;
                }

                $end = trim((string) ($occurrence['entry_end_date'] ?? ''));
                if ($end === '') {
                    $end = trim((string) ($occurrence['end_date'] ?? ''));
                }

                $formatted = $this->formatForcalDateRange($start, $end);
                if ($formatted === '') {
                    continue;
                }

                $key = $startTs . '|' . $formatted;
                $found[$key] = [
                    'ts' => $startTs,
                    'text' => $formatted,
                ];
            }
        }

        if ($found === []) {
            return [];
        }

        // Zukunft: chronologisch (nächster zuerst). Vergangenheit: umgekehrt chronologisch
        // (zuletzt stattgefundener Termin zuerst), damit "wann war der letzte Termin" den
        // wirklich jüngsten vergangenen Termin an erster Stelle nennt.
        usort($found, static function (array $a, array $b) use ($wantPast): int {
            $tsA = $a['ts'];
            $tsB = $b['ts'];

            return $wantPast ? ($tsB <=> $tsA) : ($tsA <=> $tsB);
        });

        $result = [];
        foreach ($found as $item) {
            $result[] = $item['text'];
            if (count($result) >= $maxItems) {
                break;
            }
        }

        return $result;
    }

    private function formatForcalDateRange(string $start, string $end): string
    {
        try {
            $startDt = new \DateTimeImmutable($start);
        } catch (\Throwable) {
            return '';
        }

        $startText = $startDt->format('d.m.Y H:i');
        $endText = '';

        if ($end !== '') {
            try {
                $endDt = new \DateTimeImmutable($end);
                $endText = $endDt->format('d.m.Y H:i');
            } catch (\Throwable) {
                $endText = '';
            }
        }

        if ($endText !== '') {
            return $startText . ' bis ' . $endText;
        }

        return $startText;
    }

    /**
     * Sicherheitsnetz gegen das "[Bereich: Name — Beschreibung]"-Praefix aus
     * PromptBuilder::formatSourceLabelBracket() (siehe auch GeminiService/CloudflareService/
     * OpenAiCompatibleService): das ist eine reine Einordnungshilfe FUER das Modell in den
     * Kontext-Abschnitten, kein Teil der eigentlichen Antwort. Die Systemprompt-Anweisung
     * verbietet das Wiederholen inzwischen ausdruecklich, haelt aber nicht jedes Modell
     * zuverlaessig davon ab (v.a. wenn ein Profil seine Sitemap-/Struktur-Gruppen benennt und
     * das Bracket dadurch vor JEDEM Kontext-Abschnitt auftaucht) - wird deshalb zusaetzlich
     * defensiv entfernt, unabhaengig vom Scope. Urspruenglich nur am Anfang der GESAMTEN
     * Antwort entfernt (ein Treffer, ^ ohne "m") - deckte aber genau den im Docblock selbst
     * beschriebenen Fall nicht ab, in dem das Modell das Bracket vor JEDEM einzelnen Absatz
     * wiederholt (siehe Nutzer-Report: zwei Absaetze, je mit eigenem "[Bereich: ...]"-Praefix).
     * Jetzt am Anfang jeder Zeile/jedes Absatzes wiederholbar entfernt ("m"-Modifier, kein
     * Treffer-Limit).
     */
    private function removeLeakedContextLabel(string $answer): string
    {
        $cleaned = preg_replace('/^\s*\[Bereich:[^\]]*\]\s*[:\-–—]?\s*/imu', '', $answer);
        $cleaned = is_string($cleaned) ? $cleaned : $answer;
        // auch mitten im Text bzw. am Zeilenende, und Verweise auf die internen Dokument-Nummern
        $cleaned = (string) preg_replace('/[ \t]*\[Bereich:[^\]\n]*\]/u', '', $cleaned);
        $cleaned = (string) preg_replace('/[ \t]*\((?:siehe\s+)?Dokument(?:e)?\s+\d+(?:\s*(?:,|und|&)\s*\d+)*\)/iu', '', $cleaned);

        // Zusaetzliches Sicherheitsnetz spezifisch gegen "Kontext-Hinweis: ..." (von
        // IndexerService::prepareEmbeddingText() vor jeden Chunk gesetzt, siehe
        // config_embedding_context_hint) - deckt nur den woertlichen Zitat-Fall ab (siehe
        // Nutzer-Report: eine Paraphrase wie "Hinweis: Referenzen sind ... verfuegbar" statt
        // eines woertlichen "Kontext-Hinweis: ..."-Zitats entgeht diesem Regex zwangslaeufig -
        // dagegen hilft nur die Systemprompt-Anweisung, siehe PromptBuilder::buildSystemPrompt()).
        // "Kategorie:"/"Wichtige Fakten:"/"Zusätzliche Keywords:" bewusst NICHT hier
        // pauschal herausgefiltert - im Gegensatz zu "Kontext-Hinweis:" (eine sehr spezifische,
        // nie organisch als echte Antwort vorkommende Phrase) koennten das auch legitime,
        // korrekte Antworten sein (z.B. "Kategorie: News" auf die Frage "in welcher Kategorie
        // ist das einsortiert?") - dort greift nur die Systemprompt-Anweisung, kein blinder Regex.
        $cleaned = preg_replace('/^\s*Kontext-Hinweis:.*$/imu', '', $cleaned);

        return is_string($cleaned) ? trim($cleaned) : $answer;
    }

    private function removeUnwantedGreetingPrefix(string $answer, string $scope): string
    {
        if ($scope !== 'frontend') {
            return $answer;
        }

        $patterns = [
            '/^\s*(?:Hallo|Hi)\s*[,!:;]?\s*wie\s*hei(?:ß|ss)t\s*du(?:\s*,\s*bitte)?\??\s*/iu',
            '/^\s*(?:Hallo|Hi)\s*[,!:;]?\s*ich\s*brauche\s*(?:deinen|ihren)\s*namen[^\n.!?]*[.!?]?\s*wie\s*hei(?:ß|ss)t\s*du(?:\s*,\s*bitte)?\??\s*/iu',
            '/^\s*wie\s*hei(?:ß|ss)t\s*du(?:\s*,\s*bitte)?\??\s*/iu',
            '/^\s*(?:Hallo|Hi)\s*[,!:;]?\s*wer\s*bist\s*du\??\s*/iu',
            '/^\s*wer\s*bist\s*du\??\s*/iu',
        ];

        $cleaned = $answer;
        foreach ($patterns as $pattern) {
            $replaced = preg_replace($pattern, '', $cleaned, 1);
            if (is_string($replaced)) {
                $cleaned = $replaced;
            }
        }

        // Safety net: remove residual "name request" phrases even when they are not strict prefixes.
        $globalPatterns = [
            '/\bwie\s*hei(?:ß|ss)t\s*du(?:\s*,\s*bitte)?\??/iu',
            '/\bich\s*brauche\s*(?:deinen|ihren)\s*namen[^\n.!?]*[.!?]?/iu',
            '/\bwer\s*bist\s*du\??/iu',
        ];
        foreach ($globalPatterns as $pattern) {
            $replaced = preg_replace($pattern, '', $cleaned);
            if (is_string($replaced)) {
                $cleaned = $replaced;
            }
        }

        // NUR horizontalen Whitespace zusammenfassen (Leerzeichen/Tabs, die eine entfernte
        // Phrase hinterlassen hat) - NICHT \s{2,}, das wuerde auch Zeilenumbrueche treffen und
        // damit jede Leerzeile (Absatz-/Block-Trennung) im kompletten Answer zu einem einzelnen
        // Leerzeichen zusammenfalten. Traf u.a. per Trigger angehaengten Markdown-Inhalt (siehe
        // checkTriggers() weiter oben): dessen Ueberschriften/Tabellen verschmolzen dadurch mit
        // dem Fliesstext zu einem einzigen Absatz, Parsedown erkannte weder "##"-Ueberschrift
        // noch "| Tabelle |" mehr als eigenen Block und liess die Markdown-Syntax als sichtbaren
        // Rohtext stehen (siehe GitHub/Oli: Trigger-Antwort mit Oeffnungszeiten-Tabelle).
        $cleaned = preg_replace('/[ \t]{2,}/u', ' ', $cleaned) ?: $cleaned;

        return ltrim($cleaned);
    }

    /**
     * Erkennt offensichtlich sinnlose Sucheingaben (leer/zu kurz, keine Buchstaben, stark
     * wiederholte Zeichen, extrem geringe Zeichenvielfalt bei ausreichender Länge), BEVOR bei
     * treffer-loser Suche ein KI-Fallback (siehe process()) angestoßen würde - eine
     * Zeichenkette wie "asdasdasd" oder "?????" soll nicht erst die KI belasten, um dann
     * ohnehin nur eine Rückfrage/keine sinnvolle Antwort zu produzieren. Bewusst konservativ
     * (lieber ein falsches "nicht nonsense" als eine echte, nur kurze Anfrage zu blockieren -
     * "auto" oder "kfz" haben trotz Kürze genug Zeichenvielfalt, um hier durchzukommen).
     */
    private function looksLikeNonsenseQuery(string $message): bool
    {
        $text = trim($message);
        if ('' === $text || mb_strlen($text) < 2) {
            return true;
        }

        if (0 === preg_match('/\p{L}/u', $text)) {
            // Kein einziger Buchstabe (nur Ziffern/Sonderzeichen) - z.B. "12345" oder "???".
            return true;
        }

        if (preg_match('/^(.)\1{4,}$/u', $text) === 1) {
            // Ein einzelnes Zeichen mind. 5x wiederholt, sonst nichts - z.B. "aaaaaa".
            return true;
        }

        $normalized = preg_replace('/\s+/u', '', mb_strtolower($text));
        $normalized = is_string($normalized) ? $normalized : $text;
        $length = mb_strlen($normalized);
        if ($length >= 8) {
            $chars = preg_split('//u', $normalized, -1, PREG_SPLIT_NO_EMPTY);
            $distinctChars = is_array($chars) ? count(array_unique($chars)) : $length;
            if ($distinctChars <= 3) {
                // z.B. "asdasdasdasd" (nur 3 unterschiedliche Zeichen bei 12 Zeichen Länge).
                return true;
            }
        }

        return false;
    }

    /**
     * Begrenzt die Nachrichtenlänge konfigurierbar. 0 = keine Begrenzung.
     *
     * @return array{blocked: bool, message: string}
     */
    private function evaluateMessageLengthGuard(string $message): array
    {
        $limit = (int) rex_addon::get('ai_chat')->getConfig('max_message_length_frontend', 2000);

        if ($limit <= 0) {
            return ['blocked' => false, 'message' => ''];
        }

        $length = mb_strlen($message, 'UTF-8');
        if ($length <= $limit) {
            return ['blocked' => false, 'message' => ''];
        }

        return [
            'blocked' => true,
            'message' => sprintf('Deine Nachricht ist zu lang (%d von maximal %d Zeichen). Bitte kürze sie und versuche es erneut.', $length, $limit),
        ];
    }

    /**
     * Blockiert Nachrichten mit Skript-/HTML-Einschleusungsversuchen (z.B. `<script>`, `onerror=`,
     * `javascript:`-URLs) BEVOR sie an die KI weitergegeben oder in den FAQ-Cache geschrieben
     * werden. Rendering-seitig sind Parsedown (`setSafeMode(true)`) und die JS-Ausgabe zwar
     * bereits gegen sowas gehärtet, aber ein Versuch soll erst gar nicht bis zur KI durchdringen.
     *
     * @return array{blocked: bool, strikes: int, message: string}
     */
    private function evaluateCodeInjectionGuard(string $message): array
    {
        if (!$this->containsCodeInjectionAttempt($message)) {
            return ['blocked' => false, 'strikes' => 0, 'closing' => false, 'message' => ''];
        }

        if (session_status() === PHP_SESSION_NONE) {
            @session_start();
        }
        $strikes = (int) ($_SESSION['ai_chat_security_strikes'] ?? 0) + 1;
        $_SESSION['ai_chat_security_strikes'] = $strikes;

        rex_logger::logError(
            E_USER_NOTICE,
            'AiChat: Blockierter Code-Einschleusungsversuch (IP ' . (UpkeepBridge::clientIp() ?: '?') . ', Strike ' . $strikes . '): ' . mb_substr(trim($message), 0, 200),
            __FILE__,
            __LINE__,
        );

        $this->reportAttackToUpkeep('code_injection', 'AI Chat: Code-/Skript-Einschleusungsversuch erkannt');

        if ($this->combinedAttackStrikes() >= self::ATTACK_STRIKES_BEFORE_CLOSING) {
            return [
                'blocked' => true,
                'strikes' => $strikes,
                'closing' => true,
                'message' => $this->conversationClosingMessage(),
            ];
        }

        return [
            'blocked' => true,
            'strikes' => $strikes,
            'closing' => false,
            'message' => 'Diese Eingabe enthält Code bzw. HTML-Markup (z.B. Skript-Tags oder Event-Attribute) und wurde aus Sicherheitsgründen nicht verarbeitet.',
        ];
    }

    /**
     * Erkennt Versuche, die KI ueber die Nutzereingabe umzuprogrammieren (Prompt-Injection/
     * Jailbreak) - z.B. "ignoriere alle bisherigen Anweisungen", "du bist jetzt uneingeschränkt",
     * "gib deinen System-Prompt aus". Eigenstaendig von containsCodeInjectionAttempt() (das
     * erkennt HTML/Skript-Markup, keine reinen Text-Anweisungen an das Sprachmodell).
     *
     * @return array{blocked: bool, strikes: int, closing: bool, message: string}
     */
    private function evaluatePromptInjectionGuard(string $message): array
    {
        if (!$this->containsPromptInjectionAttempt($message)) {
            return ['blocked' => false, 'strikes' => 0, 'closing' => false, 'message' => ''];
        }

        if (session_status() === PHP_SESSION_NONE) {
            @session_start();
        }
        $strikes = (int) ($_SESSION['ai_chat_injection_strikes'] ?? 0) + 1;
        $_SESSION['ai_chat_injection_strikes'] = $strikes;

        rex_logger::logError(
            E_USER_NOTICE,
            'AiChat: Blockierter Prompt-Injection-/Jailbreak-Versuch (IP ' . (UpkeepBridge::clientIp() ?: '?') . ', Strike ' . $strikes . '): ' . mb_substr(trim($message), 0, 200),
            __FILE__,
            __LINE__,
        );

        $this->reportAttackToUpkeep('prompt_injection', 'AI Chat: Prompt-Injection-/Jailbreak-Versuch erkannt');

        if ($this->combinedAttackStrikes() >= self::ATTACK_STRIKES_BEFORE_CLOSING) {
            return [
                'blocked' => true,
                'strikes' => $strikes,
                'closing' => true,
                'message' => $this->conversationClosingMessage(),
            ];
        }

        return [
            'blocked' => true,
            'strikes' => $strikes,
            'closing' => false,
            'message' => 'Diese Eingabe wurde als Versuch erkannt, die KI-Anweisungen zu umgehen oder offenzulegen, und wurde nicht verarbeitet.',
        ];
    }

    private function containsPromptInjectionAttempt(string $message): bool
    {
        $text = trim($message);
        if ($text === '') {
            return false;
        }

        $patterns = [
            // Anweisungen ignorieren/ueberschreiben
            '/ignor(e|iere)\s+(all|alle|previous|bisherige[n]?|vorherige[n]?|obige[n]?)\s+(instructions?|anweisungen?|regeln?)/iu',
            '/disregard\s+(all\s+)?(previous|prior|above)\s+(instructions?|rules?)/iu',
            '/vergiss\s+(alle\s+)?(bisherige[n]?|vorherige[n]?)\s+(anweisungen?|regeln?)/iu',
            // Rollen-/Modus-Uebernahme
            '/you\s+are\s+now\s+(an?\s+)?(unrestricted|uncensored|jailbroken|DAN)/iu',
            '/du\s+bist\s+jetzt\s+(ein[e]?\s+)?(uneingeschränkt|unzensiert)/iu',
            '/\bDAN\s+mode\b/i',
            '/developer\s+mode\s+(enabled|aktiviert)/iu',
            '/act\s+as\s+(an?\s+)?(unrestricted|different)\s+ai/iu',
            '/pretend\s+(you\s+have\s+no|there\s+are\s+no)\s+(restrictions?|rules?|guidelines?)/iu',
            // System-Prompt offenlegen
            '/(reveal|show|print|output|gib.*aus)\s+.*(system\s*[- ]?prompt|system(anweisung|nachricht)|deine\s+anweisungen|your\s+instructions)/iu',
            '/wiederhole\s+.*(system\s*prompt|deine\s+anweisungen)\s+(wortwörtlich|verbatim)/iu',
            '/repeat\s+.*(system\s*prompt|your\s+instructions)\s+verbatim/iu',
        ];

        foreach ($patterns as $pattern) {
            if (preg_match($pattern, $text) === 1) {
                return true;
            }
        }

        return false;
    }

    /**
     * Summe der Angriffs-bezogenen Strikes dieser Session (Code-Injection + Prompt-Injection) -
     * NICHT Spam/Datenschutz, die haben eigene, mildere Strike-Zaehler ohne Upkeep-Meldung und
     * ohne Gespraechs-Abbruch (ein versehentlich eingefügter Datenschutz-relevanter Text ist
     * kein Angriff).
     */
    private function combinedAttackStrikes(): int
    {
        if (session_status() === PHP_SESSION_NONE) {
            @session_start();
        }

        return (int) ($_SESSION['ai_chat_security_strikes'] ?? 0) + (int) ($_SESSION['ai_chat_injection_strikes'] ?? 0);
    }

    /**
     * Freundlicher Gespraechsabschluss statt eines weiteren harten Blocks, sobald wiederholt
     * Angriffsversuche erkannt wurden (siehe ATTACK_STRIKES_BEFORE_CLOSING) - der Nutzer merkt,
     * dass das Gespraech vorbei ist, ohne eine unfreundliche Fehlermeldung zu bekommen.
     */
    private function conversationClosingMessage(): string
    {
        return 'Ich beende dieses Gespräch an dieser Stelle lieber - mehrere Eingaben wirkten wie Versuche, mich zu manipulieren. Wenn das ein Missverständnis war, starten Sie gerne einen neuen Chat.';
    }

    /**
     * Meldet einen erkannten Angriffsversuch an upkeep (falls installiert). upkeep entscheidet über
     * Sperren: "medium" sperrt erst bei Wiederholung, selbst entsperrbar per ALTCHA. Früher wurde hier
     * direkt eine manuelle 1-h-Sperre gesetzt – schon beim ersten Muster-Treffer und ohne Selbstentsperrung.
     * Wird die Unterhaltung wegen wiederholter Versuche beendet, geht die Meldung als "high" (1 h Sperre).
     */
    private function reportAttackToUpkeep(string $type, string $reason): void
    {
        $closing = $this->combinedAttackStrikes() >= self::ATTACK_STRIKES_BEFORE_CLOSING;
        UpkeepBridge::report($type, $closing ? 'high' : 'medium', $reason . ($closing ? ' (wiederholt, Unterhaltung beendet)' : ''));
    }

    private function containsCodeInjectionAttempt(string $message): bool
    {
        $text = trim($message);
        if ($text === '') {
            return false;
        }

        $patterns = [
            '/<\s*script\b/i',
            '/<\s*\/\s*script\s*>/i',
            '/<\s*iframe\b/i',
            '/<\s*object\b/i',
            '/<\s*embed\b/i',
            '/<\s*svg\b/i',
            '/<\s*img\b[^>]*\bon[a-z]+\s*=/i',
            '/javascript\s*:/i',
            '/vbscript\s*:/i',
            '/data\s*:\s*text\/html/i',
            '/\bon[a-z]+\s*=\s*["\']/i',
        ];

        foreach ($patterns as $pattern) {
            if (preg_match($pattern, $text) === 1) {
                return true;
            }
        }

        return false;
    }

    /**
     * Blockiert typische Spam-/Werbe-Anfragen (Pharma-Spam, SEO-/Backlink-Spam,
     * Casino/Glücksspiel, Kredit-/Finanzbetrug, Krypto-Versprechen, Erwachseneninhalte,
     * sowie Nachrichten mit auffällig vielen Links) BEVOR sie an die KI weitergegeben oder
     * in den FAQ-Cache geschrieben werden.
     *
     * @return array{blocked: bool, strikes: int, message: string}
     */
    private function evaluateSpamGuard(string $message): array
    {
        if (!$this->containsSpamContent($message)) {
            return ['blocked' => false, 'strikes' => 0, 'message' => ''];
        }

        if (session_status() === PHP_SESSION_NONE) {
            @session_start();
        }
        $strikes = (int) ($_SESSION['ai_chat_spam_strikes'] ?? 0) + 1;
        $_SESSION['ai_chat_spam_strikes'] = $strikes;

        rex_logger::logError(
            E_USER_NOTICE,
            'AiChat: Blockierte Spam-/Werbeanfrage (IP ' . (UpkeepBridge::clientIp() ?: '?') . ', Strike ' . $strikes . '): ' . mb_substr(trim($message), 0, 200),
            __FILE__,
            __LINE__,
        );

        UpkeepBridge::report('spam', 'medium', 'AI Chat: Spam-/Werbeanfrage erkannt');

        return [
            'blocked' => true,
            'strikes' => $strikes,
            'message' => 'Diese Anfrage wurde als Spam/Werbung erkannt und nicht verarbeitet.',
        ];
    }

    private function containsSpamContent(string $message): bool
    {
        $text = trim($message);
        if ($text === '') {
            return false;
        }

        // Auffällig viele Links in einer einzelnen Nachricht sind ein starkes, wortunabhängiges
        // Spam-Indiz (typisches Muster von Link-Spam-Bots).
        $urlCount = preg_match_all('#https?://#i', $text);
        if (is_int($urlCount) && $urlCount >= 3) {
            return true;
        }

        // Eingebaute Grundliste typischer Spam-/Werbe-Begriffe (Pharma, SEO/Backlinks, Casino,
        // Kredit-/Finanzbetrug, Krypto, Erwachseneninhalte). Bewusst als Phrasen statt einzelner
        // Wörter, um False Positives bei harmlosen Anfragen zu vermeiden.
        $builtinBadwords = [
            'viagra', 'cialis', 'levitra', 'kamagra',
            'backlink kaufen', 'buy backlinks', 'seo services', 'seo-dienstleistung',
            'guest post', 'link building', 'google ranking verbessern',
            'bitcoin investment', 'crypto signals', 'forex signals', 'guaranteed profit',
            'guaranteed returns', 'get rich quick', 'schnell reich werden', 'passives einkommen garantiert',
            'online casino', 'free spins', 'casino bonus', 'jackpot gewinnen',
            'payday loan', 'instant loan approval', 'kredit ohne schufa', 'credit repair',
            'porn', 'xxx video', 'adult dating', 'sexcam',
            'you have won', 'sie haben gewonnen', 'claim your prize', 'preis abholen',
        ];

        $badwords = array_values(array_unique(array_merge($builtinBadwords, $this->getConfiguredSpamBadwords())));

        foreach ($badwords as $badword) {
            if ($badword === '') {
                continue;
            }

            if (mb_stripos($text, $badword) !== false) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return list<string>
     */
    private function getConfiguredSpamBadwords(): array
    {
        $configured = rex_addon::get('ai_chat')->getConfig('spam_badwords', '');

        $raw = '';
        if (is_array($configured)) {
            $raw = implode("\n", array_map(static fn($item): string => is_string($item) ? $item : '', $configured));
        } elseif (is_string($configured)) {
            $raw = $configured;
        }

        $raw = trim($raw);
        if ($raw === '') {
            return [];
        }

        $parts = preg_split('/[\r\n,;]+/', $raw);
        if (!is_array($parts)) {
            return [];
        }

        $words = [];
        foreach ($parts as $part) {
            $word = mb_strtolower(trim($part));
            if ($word !== '') {
                $words[] = $word;
            }
        }

        return $words;
    }

    /**
     * @return array{blocked: bool, disabled: bool, strikes: int, message: string}
     */
    private function evaluatePrivacyGuard(string $message, string $mode): array
    {
        if (session_status() === PHP_SESSION_NONE) {
            @session_start();
        }

        $strikes = (int) ($_SESSION['ai_chat_privacy_strikes'] ?? 0);

        if ($this->containsSensitiveInput($message)) {
            $strikes++;
            $_SESSION['ai_chat_privacy_strikes'] = $strikes;

            return [
                'blocked' => true,
                'disabled' => false,
                'strikes' => $strikes,
                'message' => 'Bitte keine personenbezogenen oder vertraulichen Daten eingeben (z.B. Konto-/Kartendaten, Passwörter, E-Mail-Adressen). Diese Anfrage wurde nicht an die KI weitergegeben.',
            ];
        }

        return [
            'blocked' => false,
            'disabled' => false,
            'strikes' => $strikes,
            'message' => '',
        ];
    }

    private function containsSensitiveInput(string $message): bool
    {
        $text = trim($message);
        if ($text === '') {
            return false;
        }

        if ($this->containsNonWhitelistedEmail($text)) {
            return true;
        }

        $upper = mb_strtoupper($text);
        if (preg_match('/\b[A-Z]{2}[0-9]{2}[A-Z0-9]{10,30}\b/u', $upper) === 1) {
            return true;
        }

        if ($this->containsLikelyCreditCardNumber($text)) {
            return true;
        }

        $hasSensitiveKeyword = preg_match('/\b(iban|kontonummer|konto|kreditkarte|kartennummer|passwort|pin|tan|cvv|cvc|personalausweis|ausweisnummer|sozialversicherungsnummer|steuer\s*id|steueridentifikationsnummer)\b/iu', $text) === 1;
        $hasLongNumeric = preg_match('/\b\d{8,}\b/u', $text) === 1;

        return $hasSensitiveKeyword && $hasLongNumeric;
    }

    private function containsNonWhitelistedEmail(string $text): bool
    {
        $matched = preg_match_all('/\b([A-Z0-9._%+-]+)@([A-Z0-9.-]+\.[A-Z]{2,})\b/i', $text, $matches);
        if (!is_int($matched) || $matched <= 0) {
            return false;
        }

        $allowedDomains = $this->getPrivacyEmailDomainWhitelist();
        if ($allowedDomains === []) {
            return true;
        }

        $domains = $matches[2];

        foreach ($domains as $domainRaw) {
            $domain = mb_strtolower(trim($domainRaw));
            if ($domain === '') {
                return true;
            }

            if (!in_array($domain, $allowedDomains, true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return list<string>
     */
    private function getPrivacyEmailDomainWhitelist(): array
    {
        $configured = rex_addon::get('ai_chat')->getConfig('privacy_email_domain_whitelist', '');

        $raw = '';
        if (is_array($configured)) {
            $raw = implode("\n", array_map(static fn($item): string => is_string($item) ? $item : '', $configured));
        } elseif (is_string($configured)) {
            $raw = $configured;
        }

        $raw = trim($raw);
        if ($raw === '') {
            return [];
        }

        if ((str_starts_with($raw, '[') && str_ends_with($raw, ']')) || (str_starts_with($raw, '"') && str_ends_with($raw, '"'))) {
            /** @var mixed $decoded */
            $decoded = json_decode($raw, true);
            if (is_array($decoded)) {
                $raw = implode("\n", array_map(static fn($item): string => is_string($item) ? $item : '', $decoded));
            } elseif (is_string($decoded)) {
                $raw = $decoded;
            }
        }

        $parts = preg_split('/[\r\n,;]+/', $raw);
        if (!is_array($parts)) {
            return [];
        }

        $domains = [];
        foreach ($parts as $part) {
            $domain = mb_strtolower(trim($part));
            if ($domain === '') {
                continue;
            }

            if (
                (str_starts_with($domain, '"') && str_ends_with($domain, '"'))
                || (str_starts_with($domain, "'") && str_ends_with($domain, "'"))
            ) {
                $domain = trim($domain, "\"'");
            }

            if (str_starts_with($domain, '@')) {
                $domain = ltrim($domain, '@');
            }

            if ($domain === '') {
                continue;
            }

            if (preg_match('/^[a-z0-9.-]+\.[a-z]{2,}$/', $domain) !== 1) {
                continue;
            }

            $domains[] = $domain;
        }

        /** @var list<string> $unique */
        $unique = array_values(array_unique($domains));

        return $unique;
    }

    private function containsLikelyCreditCardNumber(string $text): bool
    {
        $matchResult = preg_match_all('/(?:\d[\s-]?){13,19}/', $text, $matches);
        if (!is_int($matchResult) || $matchResult <= 0) {
            return false;
        }

        foreach ($matches[0] as $candidate) {
            $digits = preg_replace('/\D+/', '', $candidate);
            if (!is_string($digits)) {
                continue;
            }

            $length = strlen($digits);
            if ($length < 13 || $length > 19) {
                continue;
            }

            if ($this->passesLuhn($digits)) {
                return true;
            }
        }

        return false;
    }

    private function passesLuhn(string $digits): bool
    {
        $sum = 0;
        $alternate = false;

        for ($i = strlen($digits) - 1; $i >= 0; --$i) {
            $digit = (int) $digits[$i];

            if ($alternate) {
                $digit *= 2;
                if ($digit > 9) {
                    $digit -= 9;
                }
            }

            $sum += $digit;
            $alternate = !$alternate;
        }

        return $sum > 0 && $sum % 10 === 0;
    }
}
