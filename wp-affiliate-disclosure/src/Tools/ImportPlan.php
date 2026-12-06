<?php
declare(strict_types=1);
namespace WPADC\Tools;

defined( 'ABSPATH' ) || exit;

/**
 * Server-side import plan (fix 05.4 / 05.5; 2.0 TL-9, TL-23). Built by
 * Importer::validate(), stored in the per-user plan transient, and the only
 * input of commit.
 */
final class ImportPlan {

    /**
     * Incoming rules, in file order. Each: name, original_name, renamed,
     * post_status, meta (unprefixed meta key => value), extra_meta
     * (key => string), label, style_mode, index (1-based position in the
     * file), and after Importer::resolve() match_id (the current rule a
     * Replace updates in place, 0 = new) and changes (field diffs, empty for
     * an unchanged match). On the free tier the list is already capped and
     * stripped (Importer::apply_free_tier()).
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

    /** @var array[] Current rules a Replace deletes: id, name (unmatched current rules, TL-9). */
    public $rules_to_remove = [];

    /** @var int Count of $rules_to_remove. */
    public $rules_to_delete = 0;

    /** @var int Current rules (every status in RULE_STATUSES) when the plan was built. */
    public $current_count = 0;

    /** @var array Settings to write (replace mode only). */
    public $settings = [];

    /** @var array key => [ from, to ] for settings that change (replace mode only). */
    public $settings_changes = [];

    /** @var array[] Free-plan strips on imported rules ("Changed by plan" rows, TL-14): name, changes (texts). */
    public $tier_changes = [];

    /** @var bool Whether a rule was not imported because of the free rule limit. */
    public $tier_capped = false;

    /** @var array Always empty (no custom template store). */
    public $templates_to_add = [];

    /** @var array Always empty (no custom preset store). */
    public $presets_to_add = [];

    /** @var string[] */
    public $warnings = [];

    /** @var string merge|replace */
    public $mode = 'merge';

    /** @var string Name of the file the plan was built from. */
    public $file_name = '';

    /** @var bool Whether the file came from this site (post refs keep their IDs). */
    public $same_site = false;

    public function to_array(): array {
        return [
            'mode'             => $this->mode,
            'file_name'        => $this->file_name,
            'rules_to_add'     => $this->rules_to_add,
            'rules_to_skip'    => $this->rules_to_skip,
            'rules_to_remove'  => $this->rules_to_remove,
            'rules_to_delete'  => $this->rules_to_delete,
            'current_count'    => $this->current_count,
            'settings'         => $this->settings,
            'settings_changes' => $this->settings_changes,
            'tier_changes'     => $this->tier_changes,
            'tier_capped'      => $this->tier_capped,
            'templates_to_add' => $this->templates_to_add,
            'presets_to_add'   => $this->presets_to_add,
            'warnings'         => $this->warnings,
            'same_site'        => $this->same_site,
        ];
    }

    public static function from_array( array $data ): self {
        $plan = new self();
        $plan->mode             = 'replace' === ( $data['mode'] ?? '' ) ? 'replace' : 'merge';
        $plan->file_name        = (string) ( $data['file_name'] ?? '' );
        $plan->rules_to_add     = array_values( (array) ( $data['rules_to_add'] ?? [] ) );
        $plan->rules_to_skip    = array_values( (array) ( $data['rules_to_skip'] ?? [] ) );
        $plan->rules_to_remove  = array_values( (array) ( $data['rules_to_remove'] ?? [] ) );
        $plan->rules_to_delete  = (int) ( $data['rules_to_delete'] ?? 0 );
        $plan->current_count    = (int) ( $data['current_count'] ?? 0 );
        $plan->settings         = (array) ( $data['settings'] ?? [] );
        $plan->settings_changes = (array) ( $data['settings_changes'] ?? [] );
        $plan->tier_changes     = array_values( (array) ( $data['tier_changes'] ?? [] ) );
        $plan->tier_capped      = ! empty( $data['tier_capped'] );
        $plan->templates_to_add = (array) ( $data['templates_to_add'] ?? [] );
        $plan->presets_to_add   = (array) ( $data['presets_to_add'] ?? [] );
        $plan->warnings         = array_values( array_map( 'strval', (array) ( $data['warnings'] ?? [] ) ) );
        $plan->same_site        = ! empty( $data['same_site'] );
        return $plan;
    }

    /**
     * The review the Tools screen shows (TL-23 `plan`).
     *
     * `{ mode, file_name, added: [ { name, placements, placements_text,
     * status } ], changed: [ { id, name, changes: [ { field, label, from,
     * to, from_text, to_text } ] } ], unchanged: [ { id, name } ], removed:
     * [ { id, name } ], renamed: [ { from, to } ], skipped: [ { index, name,
     * reason } ], changed_by_plan: [ { name, changes } ], warnings,
     * settings_changes: [ { key, label, from, to, from_text, to_text } ],
     * totals: { added, changed, removed, unchanged, skipped, renamed },
     * confirm_label, confirm_question, can_commit, reason }`.
     *
     * Rule names and texts are display text: entities decoded, so a stored
     * "Brew &amp; Bean" reads "Brew & Bean" (bug 4); the plan keeps its bytes.
     *
     * @param array[] $settings_rows Settings changes as rows (Importer::settings_rows()).
     */
    public function to_review( array $settings_rows ): array {
        $added     = [];
        $changed   = [];
        $unchanged = [];
        $renamed   = [];
        foreach ( $this->rules_to_add as $rule ) {
            $match = (int) ( $rule['match_id'] ?? 0 );
            if ( 'replace' === $this->mode && $match > 0 ) {
                $row = [ 'id' => $match, 'name' => Importer::plain_text( (string) ( $rule['match_name'] ?? $rule['name'] ?? '' ) ) ];
                if ( ! empty( $rule['changes'] ) ) {
                    $row['changes'] = array_values( (array) $rule['changes'] );
                    $changed[]      = $row;
                } else {
                    $unchanged[] = $row;
                }
                continue;
            }
            $placements = Exporter::placements_from_csv( (string) ( $rule['meta']['statement_position'] ?? '' ) );
            $added[]    = [
                'name'            => Importer::plain_text( (string) ( $rule['name'] ?? '' ) ),
                'placements'      => $placements,
                'placements_text' => Importer::placements_text( $placements ),
                'status'          => (string) ( $rule['post_status'] ?? 'publish' ),
            ];
            if ( ! empty( $rule['renamed'] ) ) {
                $renamed[] = [ 'from' => Importer::plain_text( (string) ( $rule['original_name'] ?? '' ) ), 'to' => Importer::plain_text( (string) ( $rule['name'] ?? '' ) ) ];
            }
        }

        $skipped = array_map( static function ( $row ) {
            return [
                'index'  => (int) ( $row['index'] ?? 0 ),
                'name'   => Importer::plain_text( (string) ( $row['name'] ?? '' ) ),
                'reason' => (string) ( $row['reason'] ?? '' ),
            ];
        }, $this->rules_to_skip );

        $removed = array_map( static function ( $row ) {
            return [ 'id' => (int) ( $row['id'] ?? 0 ), 'name' => Importer::plain_text( (string) ( $row['name'] ?? '' ) ) ];
        }, $this->rules_to_remove );

        $totals = [
            'added'     => count( $added ),
            'changed'   => count( $changed ),
            'removed'   => count( $removed ),
            'unchanged' => count( $unchanged ),
            'skipped'   => count( $skipped ),
            'renamed'   => count( $renamed ),
        ];

        $incoming = count( $this->rules_to_add );
        if ( 'replace' === $this->mode ) {
            $current          = $this->current_count;
            $confirm_label    = sprintf(
                /* translators: %d: number of rules on the site now (CF-7). */
                _n( 'Replace %d rule', 'Replace %d rules', $current, 'wp-affiliate-disclosure' ),
                $current
            );
            $confirm_question = sprintf(
                /* translators: 1: number of rules on the site now, 2: number of rules in the file (CF-7). */
                _n( 'Replace your %1$d rule with %2$d from the file?', 'Replace your %1$d rules with %2$d from the file?', $current, 'wp-affiliate-disclosure' ),
                $current,
                $incoming
            );
            $can_commit = $totals['added'] + $totals['changed'] + $totals['removed'] > 0 || [] !== $settings_rows;
            $reason     = $can_commit ? null : __( 'The file matches your rules. Nothing would change.', 'wp-affiliate-disclosure' );
        } else {
            $confirm_label    = sprintf(
                /* translators: %d: number of rules the import adds (TL-10). */
                _n( 'Import %d rule', 'Import %d rules', $totals['added'], 'wp-affiliate-disclosure' ),
                $totals['added']
            );
            $confirm_question = null;
            $can_commit       = $totals['added'] > 0;
            $reason           = null;
            if ( ! $can_commit ) {
                $reason = $this->tier_capped
                    ? __( 'Nothing to import on the free plan.', 'wp-affiliate-disclosure' )
                    : __( 'The file has no rules to import.', 'wp-affiliate-disclosure' );
            }
        }

        return [
            'mode'             => $this->mode,
            'file_name'        => $this->file_name,
            'added'            => $added,
            'changed'          => $changed,
            'unchanged'        => $unchanged,
            'removed'          => $removed,
            'renamed'          => $renamed,
            'skipped'          => $skipped,
            'changed_by_plan'  => array_values( array_map( static function ( $row ) {
                if ( is_array( $row ) && isset( $row['name'] ) ) {
                    $row['name'] = Importer::plain_text( (string) $row['name'] );
                }
                return $row;
            }, $this->tier_changes ) ),
            'warnings'         => $this->warnings,
            'settings_changes' => $settings_rows,
            'totals'           => $totals,
            'confirm_label'    => $confirm_label,
            'confirm_question' => $confirm_question,
            'can_commit'       => $can_commit,
            'reason'           => $reason,
        ];
    }
}
