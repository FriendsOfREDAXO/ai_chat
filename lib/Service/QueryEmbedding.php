<?php

namespace FriendsOfRedaxo\AiChat\Service;

use rex_addon;

/**
 * Bereitet Suchanfragen für das Embedding vor. Viele aktuelle Embedding-Modelle sind asymmetrisch
 * trainiert: Anfragen bekommen eine Aufgaben-Anweisung bzw. ein Präfix, Inhalte nicht. Ohne diese
 * Vorbereitung landen kurze Fragen oft bei Seiten, die nur ähnliche Fragen auflisten.
 *
 * Einstellung `embedding_query_instruction`: 'auto' (Standard, erkennt das Modell am Namen),
 * 'off' oder ein eigener Anweisungstext (wird im Qwen-Format vorangestellt).
 */
final class QueryEmbedding
{
    public const DEFAULT_TASK = 'Given a question or search terms from a website visitor, retrieve the website passages that answer it';

    public static function prepare(string $query): string
    {
        $query = trim($query);
        if ('' === $query) {
            return $query;
        }
        $prefix = self::prefix();

        return '' === $prefix ? $query : $prefix . $query;
    }

    /**
     * Präfix für die aktuelle Einstellung und das konfigurierte Embedding-Modell ('' = keins).
     */
    public static function prefix(): string
    {
        $addon = rex_addon::get('ai_chat');
        $setting = trim((string) $addon->getConfig('embedding_query_instruction', 'auto'));
        if ('off' === $setting) {
            return '';
        }
        if ('' !== $setting && 'auto' !== $setting) {
            return 'Instruct: ' . $setting . "\nQuery: ";
        }

        return self::prefixForModel(self::embeddingModel());
    }

    public static function prefixForModel(string $model): string
    {
        $model = strtolower($model);
        if ('' === $model) {
            return '';
        }
        // Qwen3-Embedding, gte-Qwen2-instruct: Anweisung + Query
        if (str_contains($model, 'qwen3-embedding') || str_contains($model, 'gte-qwen')) {
            return 'Instruct: ' . self::DEFAULT_TASK . "\nQuery: ";
        }
        // multilingual-e5 (nicht die -instruct-Variante): "query: " / "passage: "
        if (preg_match('/(^|[\/:_-])(multilingual-)?e5(-|$|:)/', $model) && !str_contains($model, 'instruct')) {
            return 'query: ';
        }
        if (str_contains($model, 'e5') && str_contains($model, 'instruct')) {
            return 'Instruct: ' . self::DEFAULT_TASK . "\nQuery: ";
        }
        // nomic-embed-text: "search_query: " / "search_document: "
        if (str_contains($model, 'nomic-embed')) {
            return 'search_query: ';
        }
        // mxbai-embed-large: Anfragen mit Retrieval-Hinweis
        if (str_contains($model, 'mxbai-embed')) {
            return 'Represent this sentence for searching relevant passages: ';
        }

        return '';
    }

    private static function embeddingModel(): string
    {
        $addon = rex_addon::get('ai_chat');

        return match ((string) $addon->getConfig('provider', 'gemini')) {
            'openai' => (string) $addon->getConfig('openai_embedding_model', ''),
            default => '',
        };
    }
}
