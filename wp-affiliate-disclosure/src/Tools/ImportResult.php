<?php
declare(strict_types=1);
namespace WPADC\Tools;

/**
 * Outcome of Importer::commit() (the commit response body).
 */
final class ImportResult {

    /** @var string merge|replace */
    public $mode = 'merge';

    /** @var int Rules actually inserted. */
    public $rules_added = 0;

    /** @var array[] Inserts that failed: name, reason. */
    public $rules_failed = [];

    /** @var int Existing rules deleted (replace). */
    public $rules_deleted = 0;

    /** @var bool Whether `wpadc_settings` was written. */
    public $settings_updated = false;

    /** @var array|null { created_at, download_url } of the backup taken before a Replace. */
    public $backup = null;

    /** @var string[] */
    public $warnings = [];

    /** @var int[] IDs of the inserted rules (not in the response). */
    public $inserted_ids = [];

    public function to_array(): array {
        return [
            'mode'             => $this->mode,
            'rules_added'      => $this->rules_added,
            'rules_failed'     => $this->rules_failed,
            'rules_deleted'    => $this->rules_deleted,
            'settings_updated' => $this->settings_updated,
            'backup'           => $this->backup,
            'warnings'         => $this->warnings,
        ];
    }
}
