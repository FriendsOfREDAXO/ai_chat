<?php

namespace FriendsOfRedaxo\AiChat\Service;

use rex_addon;

/**
 * Hält automatisierte Zugriffe vom öffentlichen Chat-/Such-Endpunkt fern, bevor eine KI-Anfrage,
 * eine Datenbanksuche oder ein Statistik-Eintrag entsteht.
 *
 * - `bot_protection` (Standard an): leerer User-Agent oder typische Bot-/Crawler-/Werkzeug-Kennungen.
 * - `blocked_ips`: IPs und CIDR-Bereiche (IPv4/IPv6), je Zeile oder durch Komma/Leerzeichen getrennt.
 * - `blocked_user_agents`: Textstücke, je Zeile; enthält der User-Agent eines davon, wird abgewiesen.
 */
final class BotGuard
{
    private const BOT_PATTERN = '~(bot\b|bot/|crawl|spider|slurp|scrapy|headless|phantomjs|puppeteer|playwright|selenium|webdriver|'
        . 'python-requests|python-urllib|aiohttp|httpx|curl/|wget/|libwww|go-http-client|java/|okhttp|apache-httpclient|axios/|node-fetch|'
        . 'lighthouse|pagespeed|gtmetrix|facebookexternalhit|bytespider|petalbot|gptbot|ccbot|claude-web|perplexity|amazonbot|'
        . 'yandex|baiduspider|semrush|ahrefs|mj12|dotbot|dataforseo|seznam|sogou|archive\.org_bot)~i';

    public static function isBlocked(string $ip, string $userAgent): bool
    {
        return null !== self::check($ip, $userAgent);
    }

    /**
     * Grund der Abweisung: 'ip' (blocked_ips), 'user_agent' (blocked_user_agents), 'bot' (Bot-Kennung
     * oder leerer User-Agent) oder null (erlaubt).
     */
    public static function check(string $ip, string $userAgent): ?string
    {
        $addon = rex_addon::get('ai_chat');

        if ('' !== $ip && self::ipInList($ip, (string) $addon->getConfig('blocked_ips', ''))) {
            return 'ip';
        }

        $userAgent = trim($userAgent);
        foreach (self::splitList((string) $addon->getConfig('blocked_user_agents', ''), true) as $needle) {
            if ('' !== $userAgent && false !== mb_stripos($userAgent, $needle)) {
                return 'user_agent';
            }
        }

        if (!self::protectionEnabled()) {
            return null;
        }

        return '' === $userAgent || 1 === preg_match(self::BOT_PATTERN, $userAgent) ? 'bot' : null;
    }

    public static function protectionEnabled(): bool
    {
        $value = rex_addon::get('ai_chat')->getConfig('bot_protection', true);

        return !in_array($value, [false, 0, '0', '', '|0|', '||'], true);
    }

    public static function ipInList(string $ip, string $list): bool
    {
        if (false === filter_var($ip, FILTER_VALIDATE_IP)) {
            return false;
        }
        foreach (self::splitList($list, false) as $entry) {
            if (str_contains($entry, '/') ? self::inCidr($ip, $entry) : $entry === $ip) {
                return true;
            }
        }

        return false;
    }

    public static function inCidr(string $ip, string $cidr): bool
    {
        [$subnet, $bits] = explode('/', $cidr, 2) + [1 => ''];
        $ipBin = @inet_pton($ip);
        $subnetBin = @inet_pton($subnet);
        if (false === $ipBin || false === $subnetBin || strlen($ipBin) !== strlen($subnetBin) || !ctype_digit($bits)) {
            return false;
        }
        $bits = (int) $bits;
        if ($bits > strlen($ipBin) * 8) {
            return false;
        }
        $bytes = intdiv($bits, 8);
        if (0 !== strncmp($ipBin, $subnetBin, $bytes)) {
            return false;
        }
        $rest = $bits % 8;
        if (0 === $rest) {
            return true;
        }
        $mask = (0xFF << (8 - $rest)) & 0xFF;

        return (ord($ipBin[$bytes]) & $mask) === (ord($subnetBin[$bytes]) & $mask);
    }

    /** @return list<string> */
    private static function splitList(string $list, bool $linesOnly): array
    {
        $parts = preg_split($linesOnly ? '/\R/' : '/[\s,;]+/', $list) ?: [];

        return array_values(array_filter(array_map('trim', $parts), static fn (string $p): bool => '' !== $p && !str_starts_with($p, '#')));
    }
}
