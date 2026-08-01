<?php
/**
 * Internal module loader for LinguaRank AI.
 *
 * This file keeps the main plugin bootstrap small while each subsystem lives in
 * its own class file.
 */

if (!defined('ABSPATH')) {
    exit;
}

require_once __DIR__ . '/class-linguarank-ai-modules.php';
require_once __DIR__ . '/class-linguarank-ai-security.php';
require_once __DIR__ . '/class-linguarank-ai-memory-store.php';
require_once __DIR__ . '/class-linguarank-ai-usage-tracker.php';
