<?php

/** @var rex_addon $this */

// 2.10.0: Suchanfragen werden für das Embedding anders vorbereitet, alte Cache-Treffer passen nicht mehr
if (rex_version::compare($this->getVersion(), '2.10.0', '<')) {
    rex_sql::factory()->setQuery('DELETE FROM ' . rex::getTable('ai_chat_cache'));
}

require __DIR__ . '/install.php';
