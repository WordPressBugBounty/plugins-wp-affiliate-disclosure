<?php
declare(strict_types=1);
namespace WPADC\Tools;

/**
 * Server-side import plan (fix 05.4 / 05.5). Built by Importer::validate(),
 * stored in the per-user plan transient, and the only input of commit.
 */
final class ImportPlan {

    /**
     * Rules to insert. Each: name, original_name, renamed, post_status,
     * meta (unprefixed meta key => value), extra_meta (key => string) and
     * index (1-based position in the file). On the free tier the plan is
     * already capped and stripped (Importer::apply_free_tier()).
     *
     * @var array[]
     */
    public $rules_to_add = [];

    /**
     * Rules skipped by schema validation or by the free-tier limits: index
     * (1-based position in the file), name, reason.
     *
     * @var array[]
     */
    public $rules_to_skip = [];

    /** @var int Existing rules a Replace deletes (0 for merge). */
    public $rules_to_delete = 0;

    /** @var array Settings to write (replace mode only). */
    public $settings = [];

    /** @var array key => [ from, to ] for settings that change (replace mode only). */
    public $settings_changes = [];

    /** @var array Always empty in 1.5 (no custom template store). */
    public $templates_to_add = [];

    /** @var array Always empty in 1.5 (no custom preset store). */
    public $presets_to_add = [];

    /** @var string[] */
    public $warnings = [];

    /** @var string merge|replace */
    public $mode = 'merge';

    /** @var bool Whether the file came from this site (post refs keep their IDs). */
    public $same_site = false;

    public function to_array(): array {
        return [
            'mode'             => $this->mode,
            'rules_to_add'     => $this->rules_to_add,
            'rules_to_skip'    => $this->rules_to_skip,
            'rules_to_delete'  => $this->rules_to_delete,
            'settings'         => $this->settings,
            'settings_changes' => $this->settings_changes,
            'templates_to_add' => $this->templates_to_add,
            'presets_to_add'   => $this->presets_to_add,
            'warnings'         => $this->warnings,
            'same_site'        => $this->same_site,
        ];
    }

    public static function from_array( array $data ): self {
        $plan = new self();
        $plan->mode             = 'replace' === ( $data['mode'] ?? '' ) ? 'replace' : 'merge';
        $plan->rules_to_add     = array_values( (array) ( $data['rules_to_add'] ?? [] ) );
        $plan->rules_to_skip    = array_values( (array) ( $data['rules_to_skip'] ?? [] ) );
        $plan->rules_to_delete  = (int) ( $data['rules_to_delete'] ?? 0 );
        $plan->settings         = (array) ( $data['settings'] ?? [] );
        $plan->settings_changes = (array) ( $data['settings_changes'] ?? [] );
        $plan->templates_to_add = (array) ( $data['templates_to_add'] ?? [] );
        $plan->presets_to_add   = (array) ( $data['presets_to_add'] ?? [] );
        $plan->warnings         = array_values( array_map( 'strval', (array) ( $data['warnings'] ?? [] ) ) );
        $plan->same_site        = ! empty( $data['same_site'] );
        return $plan;
    }

    /**
     * The preview shown to the user (the `summary` of the validate response).
     */
    public function to_summary(): array {
        return [
            'rules_to_add'     => array_map( static function ( $rule ) {
                return [
                    'name'          => (string) ( $rule['name'] ?? '' ),
                    'original_name' => (string) ( $rule['original_name'] ?? '' ),
                    'renamed'       => ! empty( $rule['renamed'] ),
                    'post_status'   => (string) ( $rule['post_status'] ?? 'publish' ),
                ];
            }, $this->rules_to_add ),
            'rules_to_delete'  => $this->rules_to_delete,
            'rules_skipped'    => $this->rules_to_skip,
            'settings_changes' => (object) $this->settings_changes,
            'templates_to_add' => count( $this->templates_to_add ),
            'presets_to_add'   => count( $this->presets_to_add ),
            'warnings'         => $this->warnings,
        ];
    }
}
