<?php
/**
 * Translation edit locks and reviewer assignments.
 */

if (!defined('ABSPATH')) {
    exit;
}

final class LinguaRank_AI_Workflow {
    const GENERATED_FINGERPRINT = '_linguarank_ai_generated_fingerprint';
    const MANUAL_LOCK = '_linguarank_ai_manual_lock';
    const LOCK_REASON = '_linguarank_ai_lock_reason';

    public static function reviewer_meta_key($language) {
        return '_linguarank_ai_reviewer_' . sanitize_key((string) $language);
    }

    public static function assign_reviewer($source_post_id, $language, $user_id) {
        $source_post_id = absint($source_post_id);
        $user_id = absint($user_id);
        if (!$source_post_id) {
            return false;
        }
        if ($user_id && !user_can($user_id, 'linguarank_ai_review_translations')) {
            return false;
        }
        if ($user_id) {
            update_post_meta($source_post_id, self::reviewer_meta_key($language), $user_id);
        } else {
            delete_post_meta($source_post_id, self::reviewer_meta_key($language));
        }

        return true;
    }

    public static function reviewer($source_post_id, $language) {
        return absint(get_post_meta(absint($source_post_id), self::reviewer_meta_key($language), true));
    }

    public static function lock($translation_post_id, $reason = 'manual') {
        update_post_meta(absint($translation_post_id), self::MANUAL_LOCK, '1');
        update_post_meta(absint($translation_post_id), self::LOCK_REASON, sanitize_text_field((string) $reason));
    }

    public static function unlock($translation_post_id) {
        delete_post_meta(absint($translation_post_id), self::MANUAL_LOCK);
        delete_post_meta(absint($translation_post_id), self::LOCK_REASON);
    }

    public static function is_locked($translation_post_id) {
        return get_post_meta(absint($translation_post_id), self::MANUAL_LOCK, true) === '1';
    }

    public static function save_generated_fingerprint($translation_post_id, $fingerprint) {
        update_post_meta(absint($translation_post_id), self::GENERATED_FINGERPRINT, sanitize_text_field((string) $fingerprint));
        self::unlock($translation_post_id);
    }

    public static function generated_fingerprint($translation_post_id) {
        return (string) get_post_meta(absint($translation_post_id), self::GENERATED_FINGERPRINT, true);
    }
}
