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
require_once __DIR__ . '/class-linguarank-ai-segmenter.php';
require_once __DIR__ . '/class-linguarank-ai-language-bridge.php';
require_once __DIR__ . '/class-linguarank-ai-security.php';
require_once __DIR__ . '/class-linguarank-ai-memory-store.php';
require_once __DIR__ . '/class-linguarank-ai-usage-tracker.php';
require_once __DIR__ . '/class-linguarank-ai-glossary.php';
require_once __DIR__ . '/class-linguarank-ai-estimator.php';
require_once __DIR__ . '/class-linguarank-ai-workflow.php';
require_once __DIR__ . '/class-linguarank-ai-quality.php';
require_once __DIR__ . '/class-linguarank-ai-diagnostics.php';
require_once __DIR__ . '/class-linguarank-ai-woocommerce.php';
require_once __DIR__ . '/trait-linguarank-ai-content-adapters.php';
require_once __DIR__ . '/trait-linguarank-ai-translation-core.php';
require_once __DIR__ . '/trait-linguarank-ai-providers.php';
require_once __DIR__ . '/trait-linguarank-ai-admin-features.php';
require_once __DIR__ . '/class-linguarank-ai-elementor.php';
