<?php
declare(strict_types=1);
namespace WPADC\Tools;

defined( 'ABSPATH' ) || exit;

/**
 * Outcome of Importer::commit() (the commit response body, TL-24:
 * `{ imported, backup: { created_at, rule_count }|null, message }` plus the
 * counters below). `rules_added` stays on the object (the `wpadc_after_import`
 * action receives it) but left the response in 2.0.
 */
final class ImportResult {

    /** @var string merge|replace */
    public $mode = 'merge';

    /** @var int Rules actually inserted. */
    public $rules_added = 0;

    /** @var array[] Inserts that failed: name, reason. */
    public $rules_failed = [];

    /** @var int Matched rules updated in place (replace). */
    public $rules_updated = 0;

    /** @var int Matched rules left as they were (replace). */
    public $rules_unchanged = 0;

    /** @var int Rules from the file now on the site: added + updated + unchanged. */
    public $imported = 0;

    /** @var string "<n> rules imported." (Replace adds the backup sentence, TL-12). */
    public $message = '';

    /** @var int Existing rules deleted (replace). */
    public $rules_deleted = 0;

    /** @var bool Whether `wpadc_settings` was written. */
    public $settings_updated = false;

    /** @var array|null { created_at, rule_count, download_url } of the backup taken before a Replace. */
    public $backup = null;

    /** @var string[] */
    public $warnings = [];

    /** @var int[] IDs of the inserted rules (not in the response). */
    public $inserted_ids = [];

    public function to_array(): array {
        return [
            'imported'         => $this->imported,
            'message'          => $this->message,
            'mode'             => $this->mode,
            'rules_failed'     => $this->rules_failed,
            'rules_updated'    => $this->rules_updated,
            'rules_unchanged'  => $this->rules_unchanged,
            'rules_deleted'    => $this->rules_deleted,
            'settings_updated' => $this->settings_updated,
            'backup'           => $this->backup,
            'warnings'         => $this->warnings,
        ];
    }
}
