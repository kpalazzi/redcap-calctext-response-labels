<?php
/**
 * CALCTEXT Response Labels
 *
 * Provides the @RESPONSELABEL action tag for radio, dropdown, yes/no,
 * true/false and checkbox fields. Auto-creates and maintains a companion
 * fieldname_label Text field, hidden with @HIDDEN, whose @CALCTEXT shows the
 * response option label(s) chosen in the source field rather than the codes.
 *
 * REDCap can't pipe a choice label into @CALCTEXT, so the usual workaround is
 * a hand-written if() per option. This module writes and maintains that
 * logic, so REDCap's own calc engine does all the evaluation: in real time on
 * forms and surveys, on save, on import and for Data Quality rule H. No
 * JavaScript runs on data entry forms or surveys.
 *
 * The if()s are listed side by side in concat_ws(), not nested inside each
 * other: REDCap converts a nested chain one level at a time, which on long
 * lists (e.g. 850 CTCAE terms) used over 1 GB of server memory per page and
 * could stop part-way, giving a "Calculation errors exist" popup (v1.0.0).
 *
 * On the Online Designer, a MutationObserver detects field saves and
 * triggers updates via AJAX. The page reloads once when a label field is
 * created or renamed (to follow a renamed source field) so the field table
 * shows it.
 *
 * @author Kerrin Palazzi, Hunter Medical Research Institute
 */

namespace HMRI\CalctextResponseLabels;

use ExternalModules\AbstractExternalModule;

class CalctextResponseLabels extends AbstractExternalModule
{
    // REDCap finds @CALCTEXT and @CALCDATE fields by a plain text search of
    // the annotation, so the tag must never contain either: a source field
    // tagged e.g. @CALCTEXTLABEL is treated as a calc field and its own
    // value is blanked on save.
    const ACTION_TAG     = '@RESPONSELABEL';
    const DEFAULT_SUFFIX = '_label';
    const HIDDEN_TAG     = '@HIDDEN';

    /** Field types the tag works on, as stored in redcap_metadata.element_type */
    const SOURCE_TYPES = ['radio', 'select', 'checkbox', 'yesno', 'truefalse'];

    /** Fixed choices of the built-in yes/no and true/false field types */
    const FIXED_CHOICES = [
        'yesno'     => [['1', 'Yes'], ['0', 'No']],
        'truefalse' => [['1', 'True'], ['0', 'False']],
    ];

    /**
     * A label as written by quote(): a '...' or "..." string, or concat() of
     * them. The '...' form also accepts \' escapes, which earlier builds
     * wrote, so their label fields are still recognised and get updated.
     */
    const LITERAL_RE = "(?:'(?:[^'\\\\]|\\\\.)*'|\"[^\"]*\")";
    const STRING_RE  = '(?:' . self::LITERAL_RE . '|concat\(' . self::LITERAL_RE . '(?:,' . self::LITERAL_RE . ')*\))';

    /**
     * Most field references REDCap evaluates in one calc on the server.
     * Above this, LogicParser::parse() builds no function, so the label is
     * filled in on forms and surveys (JavaScript) but not on import, the
     * API, saveData() or Data Quality rule H. The label logic names the
     * source once per choice, so more choices than this trigger a warning.
     */
    const MAX_SERVER_REFERENCES = 900;

    /** @var int Current project id */
    protected $pid;

    /**
     * Returns the configured label field suffix for the current project,
     * falling back to the default '_label' if not set or invalid.
     *
     * Valid suffixes must start with an underscore and contain only lowercase
     * letters, numbers, and underscores — matching REDCap's field name rules.
     */
    protected function getSuffix(): string
    {
        $setting = trim((string)($this->getProjectSetting('label-suffix') ?? ''));

        if ($setting !== '' && preg_match('/^_[a-z0-9_]+$/', $setting)) {
            return $setting;
        }

        return self::DEFAULT_SUFFIX;
    }

    /**
     * Returns the metadata table to read and write, or null if the module
     * shouldn't change anything.
     *
     * - Development: redcap_metadata.
     * - Production in draft mode: redcap_metadata_temp, the draft the Online
     *   Designer and Data Dictionary upload work on.
     * - Production, not in draft mode: null. The live data dictionary is
     *   only changed through REDCap's draft approval, never by the module.
     */
    protected function getMetadataTable(int $project_id): ?string
    {
        $result = db_query(
            "SELECT status, draft_mode FROM redcap_projects
             WHERE project_id = " . db_escape($project_id)
        );
        $row = db_fetch_assoc($result);
        if (!$row) return null;

        if (!empty($row['draft_mode'])) return 'redcap_metadata_temp';
        if ((int)$row['status'] > 0) return null;
        return 'redcap_metadata';
    }

    // -------------------------------------------------------------------------
    // Hooks
    // -------------------------------------------------------------------------

    /**
     * Fires on every project page; does nothing except on two pages:
     *
     * - After a successful Data Dictionary upload: updates label fields
     *   straight away in PHP, silently (no banner).
     * - With an instrument open in the Online Designer: injects the JS that
     *   updates label fields via AJAX on page load and after each field
     *   save, and shows banners above the field table.
     */
    public function redcap_every_page_top($project_id)
    {
        if (!$project_id) return;

        $page = defined('PAGE') ? PAGE : '';

        // REDCap redirects here with upload_success once the uploaded
        // dictionary is committed, so the new metadata is already saved
        if (strpos($page, 'Design/data_dictionary_upload.php') !== false) {
            if (isset($_GET['upload_success'])) {
                $this->updateAllFormulas((int)$project_id);
            }
            return;
        }

        // Online Designer, instrument view only (not the instrument list),
        // so banners always appear above the field table
        if (strpos($page, 'Design/online_designer.php') === false) return;
        if (empty($_GET['page'])) return;

        // The CSRF token is required on module POST requests (framework v8+)
        $ajaxUrl = $this->getUrl('ajax/update_formulas.php');
        echo '<script>'
           . 'var calctextLabelsAjaxUrl = ' . json_encode($ajaxUrl) . ';'
           . 'var calctextLabelsProjectId = ' . intval($project_id) . ';'
           . 'var calctextLabelsCsrfToken = ' . json_encode($this->getCSRFToken()) . ';'
           . '</script>';
        $jsUrl = $this->getUrl('js/online_designer.js');
        echo '<script src="' . $jsUrl . '"></script>';
    }

    // -------------------------------------------------------------------------
    // Core update logic (called from AJAX endpoint and after DD upload)
    // -------------------------------------------------------------------------

    /**
     * Checks all @RESPONSELABEL tagged fields in a project and creates,
     * renames or updates their label fields as needed.
     *
     * Renames are handled before creation: if a tagged field has no label
     * field but an orphaned label field (one whose source no longer exists)
     * sits on the same instrument, the source was renamed, so the orphan is
     * renamed to match rather than creating a second field.
     *
     * A field that already has the label field's name but wasn't made by the
     * module is never changed; it's reported as a conflict instead.
     *
     * Label fields v1.0.0 wrote as a nested if() chain are kept as they are
     * while the source's response options are unchanged, so upgrading
     * doesn't change every label field (and every production draft) at once.
     * They're rewritten in the current form when the options change.
     *
     * @return array{status: string, created: array, renamed: array, updated: string[], relabelled: string[], conflicts: array, toolong: array}
     */
    public function updateAllFormulas(int $project_id): array
    {
        $this->pid = $project_id;

        $result = [
            'status'     => 'ok',
            'created'    => [],  // [ ['field' => ..., 'source' => ...], ... ]
            'renamed'    => [],  // [ ['from' => ..., 'to' => ..., 'references' => [...]], ... ]
            'updated'    => [],  // logic changed (response options changed)
            'relabelled' => [],  // field label wording changed
            'conflicts'  => [],  // [ ['field' => ..., 'source' => ...], ... ]
            'toolong'    => [],  // [ ['field' => source, 'form' => ..., 'choices' => n], ... ]
        ];

        $table = $this->getMetadataTable($project_id);
        if ($table === null) return $result;

        $fields = $this->getAllFields($table);
        $tagged = $this->getTaggedFields($fields);
        if (empty($tagged)) return $result;

        $suffix  = $this->getSuffix();
        $orphans = $this->findOrphanCompanions($fields, $suffix);

        // Tagged fields with no label field under their current name, and
        // which of them were renamed (matched to an orphaned label field).
        // All matches are worked out before anything is changed.
        $needing = array_values(array_filter(
            array_keys($tagged),
            fn($src) => !isset($fields[$src . $suffix])
        ));
        $matches = $this->matchOrphans($needing, $fields, $orphans);

        $changed = false;

        foreach ($tagged as $source => $choices) {
            $labelField = $source . $suffix;
            $isCheckbox = ($fields[$source]['element_type'] === 'checkbox');
            $logic      = $this->buildLogic($source, $isCheckbox, $choices);

            // Reported for every run; the Online Designer shows it only on
            // the source field's own instrument
            if (count($choices) > self::MAX_SERVER_REFERENCES) {
                $result['toolong'][] = [
                    'field'   => $source,
                    'form'    => $fields[$source]['form_name'],
                    'choices' => count($choices),
                ];
            }

            if (!isset($fields[$labelField])) {
                if (isset($matches[$source])) {
                    $orphan = $matches[$source];
                    // Only replace the label if the module wrote it; keep hand edits
                    $newLabel = $this->isModuleLabel($orphan['element_label'], $orphan['source'])
                        ? $this->buildLabel($source, $isCheckbox)
                        : null;
                    $newMisc = $this->replaceCalctext((string)$orphan['misc'], $logic);
                    $this->renameCompanionField($table, $orphan['field_name'], $labelField, $newMisc, $newLabel);
                    $result['renamed'][] = [
                        'from'       => $orphan['field_name'],
                        'to'         => $labelField,
                        'references' => $this->updateReferences($table, $orphan['field_name'], $labelField),
                    ];
                    $changed = true;
                } elseif ($this->createCompanionField($table, $fields, $source, $labelField, $logic)) {
                    $result['created'][] = ['field' => $labelField, 'source' => $source];
                    $changed = true;
                    // The insert moved every later field down one place, so
                    // re-read positions before placing the next label field
                    $fields = $this->getAllFields($table);
                }
                continue;
            }

            $existing = $fields[$labelField];

            if (!$this->isCompanionOf($existing, $source)) {
                $result['conflicts'][] = ['field' => $labelField, 'source' => $source];
                continue;
            }

            $newMisc = $this->replaceCalctext((string)$existing['misc'], $logic);
            if ($newMisc !== (string)$existing['misc']
                && !$this->isCurrentNestedLogic((string)$existing['misc'], $source, $isCheckbox, $choices)) {
                $this->updateCompanionColumn($table, $labelField, 'misc', $newMisc);
                $result['updated'][] = $labelField;
                $changed = true;
            }

            // e.g. the source changed between radio and checkbox, so the
            // label switches between "label" and "labels". Hand edits are kept.
            if ($this->needsRelabel($existing['element_label'] ?? null, $source, $isCheckbox)) {
                $this->updateCompanionColumn($table, $labelField, 'element_label', $this->buildLabel($source, $isCheckbox));
                $result['relabelled'][] = $labelField;
                $changed = true;
            }
        }

        if ($changed) $this->resetProjectCache($project_id);

        return $result;
    }

    // -------------------------------------------------------------------------
    // Field creation and updating
    // -------------------------------------------------------------------------

    /**
     * Creates the hidden label field after the source field: directly below
     * it, or below the last row of its matrix if the source is in a matrix
     * (a field inserted between matrix rows would split the matrix).
     *
     * The label field copies the source's Identifier flag, because it holds
     * the same information and must be removed from de-identified exports
     * whenever the source is.
     *
     * Returns false if nothing was inserted, so the caller doesn't report a
     * creation (the Online Designer reloads after each reported creation).
     */
    protected function createCompanionField(string $table, array $fields, string $source, string $labelField, string $logic): bool
    {
        $src      = $fields[$source];
        $newOrder = $this->insertPosition($fields, $source);

        // field_order runs across the whole project, so shift every later
        // field (on any instrument) down by one to make room
        db_query(
            "UPDATE " . $table . "
             SET field_order = field_order + 1
             WHERE project_id = " . db_escape($this->pid) . "
               AND field_order >= " . db_escape($newOrder)
        );

        $inserted = db_query(
            "INSERT INTO " . $table . "
             (project_id, field_name, form_name, field_order, element_label,
              element_type, element_enum,
              element_preceding_header, element_note,
              element_validation_type,
              element_validation_min, element_validation_max,
              field_phi, misc)
             VALUES (
               " . db_escape($this->pid) . ",
               '" . db_escape($labelField) . "',
               '" . db_escape($src['form_name']) . "',
               " . db_escape($newOrder) . ",
               '" . db_escape($this->buildLabel($source, $src['element_type'] === 'checkbox')) . "',
               'text',
               NULL, NULL, NULL, NULL, NULL, NULL,
               " . (empty($src['field_phi']) ? 'NULL' : "'1'") . ",
               '" . db_escape(self::HIDDEN_TAG . ' @CALCTEXT(' . $logic . ')') . "'
             )"
        );

        return (bool)$inserted;
    }

    /**
     * Returns the field_order the new label field takes: right after the
     * source, or after the last field of the source's matrix group.
     */
    protected function insertPosition(array $fields, string $source): int
    {
        $src   = $fields[$source];
        $order = (int)$src['field_order'];
        $grid  = (string)($src['grid_name'] ?? '');

        if ($grid !== '') {
            foreach ($fields as $row) {
                if ($row['form_name'] === $src['form_name']
                    && (string)($row['grid_name'] ?? '') === $grid) {
                    $order = max($order, (int)$row['field_order']);
                }
            }
        }

        return $order + 1;
    }

    /**
     * Renames an orphaned label field to follow its renamed source field,
     * keeping its position, and points its logic at the new name.
     *
     * Only the data dictionary is changed, matching what REDCap does when the
     * source itself is renamed: values already saved under the old names
     * stay under the old names.
     *
     * @param string|null $label New label, or null to keep the current one
     */
    protected function renameCompanionField(string $table, string $oldName, string $newName, string $misc, ?string $label): void
    {
        $labelSql = ($label === null) ? '' : ", element_label = '" . db_escape($label) . "'";

        db_query(
            "UPDATE " . $table . "
             SET field_name = '" . db_escape($newName) . "',
                 misc = '" . db_escape($misc) . "'" . $labelSql . "
             WHERE project_id = " . db_escape($this->pid) . "
               AND field_name = '" . db_escape($oldName) . "'"
        );
    }

    /**
     * After a label field is renamed, points data dictionary references to
     * its old name at the new name, so piping like [sex_label] keeps
     * working. Covers branching logic, calc equations, labels, field notes,
     * section headers and action tags (e.g. @CALCTEXT, @IF).
     *
     * Only [oldname] followed by ], : or ( is replaced, so longer names that
     * start with the same text are untouched. Alerts, Data Quality rules,
     * reports and survey settings are not in the data dictionary and are
     * not updated.
     *
     * @return string[] Fields whose metadata was changed
     */
    protected function updateReferences(string $table, string $oldName, string $newName): array
    {
        $columns = ['branching_logic', 'element_enum', 'element_label',
                    'element_note', 'element_preceding_header', 'misc'];

        // LIKE narrows the rows to check ('_' is a LIKE wildcard, so it can
        // over-match); the regex decides what is actually replaced
        $like  = "'%[" . db_escape($oldName) . "%'";
        $where = implode(' OR ', array_map(fn($c) => $c . ' LIKE ' . $like, $columns));

        $result = db_query(
            "SELECT field_name, " . implode(', ', $columns) . "
             FROM " . $table . "
             WHERE project_id = " . db_escape($this->pid) . "
               AND field_name <> '" . db_escape($newName) . "'
               AND (" . $where . ")"
        );

        $changed = [];
        while ($row = db_fetch_assoc($result)) {
            $sets = [];
            foreach ($columns as $column) {
                if ($row[$column] === null) continue;
                $updated = $this->replaceReference($row[$column], $oldName, $newName);
                if ($updated !== $row[$column]) {
                    $sets[] = $column . " = '" . db_escape($updated) . "'";
                }
            }
            if (empty($sets)) continue;

            db_query(
                "UPDATE " . $table . "
                 SET " . implode(', ', $sets) . "
                 WHERE project_id = " . db_escape($this->pid) . "
                   AND field_name = '" . db_escape($row['field_name']) . "'"
            );
            $changed[] = $row['field_name'];
        }

        return $changed;
    }

    /**
     * Replaces references to one field name with another in a piece of
     * logic or text: [old] [old:value] [old(1)] [event][old] all change,
     * [old_suffix] and [prefix_old] don't.
     */
    protected function replaceReference(string $text, string $oldName, string $newName): string
    {
        $pattern = '/\[' . preg_quote($oldName, '/') . '(?=[\]:(])/';
        return preg_replace($pattern, '[' . $newName, $text);
    }

    /**
     * Updates one metadata column of an existing label field.
     * Used for the annotation (response options changed) and the label.
     */
    protected function updateCompanionColumn(string $table, string $labelField, string $column, string $value): void
    {
        // $column is only ever passed as a literal by this class
        if (!in_array($column, ['misc', 'element_label'], true)) return;

        db_query(
            "UPDATE " . $table . "
             SET " . $column . " = '" . db_escape($value) . "'
             WHERE project_id = " . db_escape($this->pid) . "
               AND field_name = '" . db_escape($labelField) . "'"
        );
    }

    /**
     * Resets REDCap's in-memory Project object so metadata changes
     * are reflected immediately within the same request.
     */
    protected function resetProjectCache(int $project_id): void
    {
        global $Proj;
        if (isset($Proj) && $Proj->project_id == $project_id) {
            $Proj = new \Project($project_id);
        }
    }

    // -------------------------------------------------------------------------
    // Reading the data dictionary
    // -------------------------------------------------------------------------

    /**
     * Returns every field in the project's metadata table, keyed by field name.
     *
     * Reads the table directly (the draft table in production draft mode)
     * rather than via new \Project(), which always reads the live
     * redcap_metadata table and would miss tags added during a draft.
     */
    protected function getAllFields(string $table): array
    {
        $fields = [];

        $result = db_query(
            "SELECT field_name, form_name, field_order, element_type, element_enum,
                    element_label, grid_name, field_phi, misc
             FROM " . $table . "
             WHERE project_id = " . db_escape($this->pid)
        );

        while ($row = db_fetch_assoc($result)) {
            $fields[$row['field_name']] = $row;
        }

        return $fields;
    }

    /**
     * Returns the fields carrying @RESPONSELABEL that the tag works on,
     * mapped to their [code, label] choices. Tags on other field types, and
     * choice fields with no choices, are ignored.
     *
     * @return array [ 'fieldname' => [[code, label], ...], ... ]
     */
    protected function getTaggedFields(array $fields): array
    {
        $tagged = [];

        foreach ($fields as $name => $row) {
            if (!in_array($row['element_type'], self::SOURCE_TYPES, true)) continue;
            if (!$this->hasTag((string)$row['misc'])) continue;

            $choices = self::FIXED_CHOICES[$row['element_type']]
                ?? $this->parseChoices((string)$row['element_enum']);
            if (!empty($choices)) {
                $tagged[$name] = $choices;
            }
        }

        return $tagged;
    }

    /**
     * True if an annotation contains the action tag as a whole word
     * (case-insensitive, as REDCap's own action tags are), ignoring
     * commented-out lines.
     */
    protected function hasTag(string $misc): bool
    {
        return (bool)preg_match(
            '/' . preg_quote(self::ACTION_TAG, '/') . '(?![A-Za-z0-9_-])/i',
            $this->removeComments($misc)
        );
    }

    /**
     * Removes commented-out lines, the same way REDCap does
     * (LogicParser::removeCommentsAndSanitize): any line whose text starts
     * with // or #, after leading spaces, is a comment.
     */
    protected function removeComments(string $text): string
    {
        $lines = array_filter(explode("\n", $text), function ($line) {
            $s = trim($line);
            return !(strpos($s, '//') === 0 || strpos($s, '#') === 0);
        });
        return implode("\n", $lines);
    }

    /**
     * Parses REDCap's choice string into [code, label] pairs, in order.
     * REDCap stores a literal backslash-n (not a newline) between choices;
     * labels may themselves contain commas.
     *
     * @return array<int, array{0:string,1:string}>
     */
    protected function parseChoices(string $enumString): array
    {
        $choices = [];
        foreach (explode('\n', $enumString) as $option) {
            $parts = explode(',', $option, 2);
            $code  = trim($parts[0]);
            if ($code === '') continue;
            $choices[] = [$code, trim($parts[1] ?? '')];
        }
        return $choices;
    }

    // -------------------------------------------------------------------------
    // Recognising the module's own label fields
    // -------------------------------------------------------------------------

    /**
     * True if a field is a label field the module made for $source: a Text
     * field whose @CALCTEXT logic has exactly the shape buildLogic() writes
     * for that source. Anything else with the same name is left alone.
     *
     * The shape is checked rather than the exact logic, so a field still
     * counts after the source's response options change.
     */
    protected function isCompanionOf(array $row, string $source): bool
    {
        if ($row['element_type'] !== 'text') return false;

        $block = $this->findCalctext((string)$row['misc']);
        return $block !== null && $this->isGeneratedLogic($block['logic'], $source);
    }

    /**
     * True if calc logic has exactly the shape buildLogic() writes for
     * $source (single choice or checkbox), or the nested shape v1.0.0 wrote
     * for single-choice fields.
     *
     * The logic is checked one if() at a time. v1.0.0 matched it with one
     * regex over the whole logic, which on long lists (850 choices) ran out
     * of PCRE's JIT stack and failed, so the module took its own label field
     * for someone else's and stopped updating it.
     */
    protected function isGeneratedLogic(string $logic, string $source): bool
    {
        $s   = self::STRING_RE;
        $src = preg_quote($source, '/');

        // concat_ws('',if([src]='1','A',''),if([src]='2','B',''))
        $prefix = "concat_ws('',";
        if (strncmp($logic, $prefix, strlen($prefix)) === 0) {
            $item = 'if\(\[' . $src . '\]=' . $s . ',' . $s . ',\'\'\)';
            return $this->isItemList(substr($logic, strlen($prefix)), $item);
        }

        // concat_ws(', ',if([src(1)]='1','A',''),if([src(2)]='1','B',''))
        $prefix = "concat_ws(', ',";
        if (strncmp($logic, $prefix, strlen($prefix)) === 0) {
            $item = 'if\(\[' . $src . '\([^)\]]*\)\]=\'1\',' . $s . ',\'\'\)';
            return $this->isItemList(substr($logic, strlen($prefix)), $item);
        }

        // v1.0.0: if([src]='1','A',if([src]='2','B','')) - each if( opening,
        // then '' and one ) per if
        $item  = '/\Gif\(\[' . $src . '\]=' . $s . ',' . $s . ',/';
        $pos   = 0;
        $count = 0;
        while (preg_match($item, $logic, $m, 0, $pos) === 1) {
            $pos += strlen($m[0]);
            $count++;
        }
        return $count > 0 && substr($logic, $pos) === "''" . str_repeat(')', $count);
    }

    /**
     * True if $rest is one or more $item patterns separated by commas,
     * followed by the closing ) of concat_ws() and nothing else.
     */
    protected function isItemList(string $rest, string $item): bool
    {
        $pattern = '/\G' . $item . '/';
        $len     = strlen($rest);
        $pos     = 0;

        while (true) {
            if (preg_match($pattern, $rest, $m, 0, $pos) !== 1) return false;
            $pos += strlen($m[0]);
            if ($pos < $len && $rest[$pos] === ',') {
                $pos++;
                continue;
            }
            return $pos === $len - 1 && $rest[$pos] === ')';
        }
    }

    /**
     * True if an annotation's @CALCTEXT holds exactly the nested logic
     * v1.0.0 wrote for this single-choice source and its current options.
     * Such fields are left as they are (see updateAllFormulas()).
     *
     * @param array<int, array{0:string,1:string}> $choices
     */
    protected function isCurrentNestedLogic(string $misc, string $source, bool $isCheckbox, array $choices): bool
    {
        if ($isCheckbox) return false;
        $block = $this->findCalctext($misc);
        return $block !== null && $block['logic'] === $this->buildNestedLogic($source, $choices);
    }

    /**
     * Finds label fields whose source no longer exists — i.e. the source was
     * renamed (or deleted) after the label field was made.
     *
     * A field only counts if it's named <source><suffix> and is a label field
     * the module made for <source>, so hand-made fields are never touched.
     *
     * @return array [ 'old_label_field' => field row + ['source' => old source name], ... ]
     */
    protected function findOrphanCompanions(array $fields, string $suffix): array
    {
        $orphans = [];

        foreach ($fields as $name => $row) {
            if ($row['element_type'] !== 'text') continue;

            $block = $this->findCalctext((string)$row['misc']);
            if ($block === null) continue;
            // concat_ws('', (single choice), concat_ws(', ', (checkbox) or
            // a v1.0.0 nested if(
            if (!preg_match('/^(?:concat_ws\(\'(?:, )?\',)?if\(\[([a-z0-9_]+)[\]\(]/', $block['logic'], $m)) continue;
            $source = $m[1];

            // Must be named after its source and its source must be gone
            if ($name !== $source . $suffix || isset($fields[$source])) continue;
            if (!$this->isGeneratedLogic($block['logic'], $source)) continue;

            $orphans[$name] = $row + ['source' => $source];
        }

        return $orphans;
    }

    /**
     * Matches tagged fields that have no label field to orphaned label
     * fields, i.e. works out which source fields were renamed.
     *
     * 1. An orphan directly below a source — where it stays after the
     *    source is renamed in the Online Designer.
     * 2. Then, per instrument: if exactly one unmatched source and exactly
     *    one orphan are left, they're matched (covers a label field that was
     *    dragged elsewhere on the form, or one placed below a matrix).
     *
     * Anything else is ambiguous and left unmatched, so a new label field is
     * created rather than renaming the wrong one.
     *
     * @param string[] $needing Tagged fields with no label field
     * @return array [ 'source' => orphan row, ... ]
     */
    protected function matchOrphans(array $needing, array $fields, array $orphans): array
    {
        $matches = [];

        foreach ($needing as $src) {
            foreach ($orphans as $name => $orphan) {
                if ($orphan['form_name'] === $fields[$src]['form_name']
                    && (int)$orphan['field_order'] === (int)$fields[$src]['field_order'] + 1) {
                    $matches[$src] = $orphan;
                    unset($orphans[$name]);
                    break;
                }
            }
        }

        $byForm = [];
        foreach ($needing as $src) {
            if (!isset($matches[$src])) $byForm[$fields[$src]['form_name']]['src'][] = $src;
        }
        foreach ($orphans as $orphan) {
            $byForm[$orphan['form_name']]['orphans'][] = $orphan;
        }
        foreach ($byForm as $form) {
            if (count($form['src'] ?? []) === 1 && count($form['orphans'] ?? []) === 1) {
                $matches[$form['src'][0]] = $form['orphans'][0];
            }
        }

        return $matches;
    }

    // -------------------------------------------------------------------------
    // Building the label field
    // -------------------------------------------------------------------------

    /**
     * Builds the label field's label.
     *
     * The variable name is written without square brackets, because
     * [fieldname] in a label is piped.
     */
    protected function buildLabel(string $source, bool $isCheckbox): string
    {
        return '[auto-generated] Response label' . ($isCheckbox ? 's' : '') . ' for ' . $source;
    }

    /** True if a label is one the module wrote for $source (either wording). */
    protected function isModuleLabel(?string $label, string $source): bool
    {
        $pattern = '/^\[auto-generated\] Response labels? for ' . preg_quote($source, '/') . '$/';
        return (bool)preg_match($pattern, trim((string)$label));
    }

    /**
     * True if a label was written by the module but isn't the current
     * wording, so it should be updated. Hand-edited labels are kept.
     */
    protected function needsRelabel(?string $label, string $source, bool $isCheckbox): bool
    {
        return $this->isModuleLabel($label, $source)
            && trim((string)$label) !== $this->buildLabel($source, $isCheckbox);
    }

    /**
     * Builds the @CALCTEXT logic that shows the chosen response label(s).
     *
     * Single choice (radio, dropdown, yes/no, true/false), for sex with
     * 1, Female | 2, Male: one if() per option, side by side. Only the
     * chosen option's if() gives a label; the others give '' and are
     * skipped:
     *   concat_ws('',if([sex]='1','Female',''),if([sex]='2','Male',''))
     *
     * Checkbox: the ticked options' labels in choice order, joined with
     * ', ' (concat_ws skips the blank ones), for colours with
     * 1, Red | 2, Green | 3, Blue:
     *   concat_ws(', ',if([colours(1)]='1','Red',''),if([colours(2)]='1','Green',''),if([colours(3)]='1','Blue',''))
     *
     * Blank or unanswered gives an empty value, so nothing is saved for
     * records where the source is blank.
     *
     * @param array<int, array{0:string,1:string}> $choices
     */
    protected function buildLogic(string $source, bool $isCheckbox, array $choices): string
    {
        if ($isCheckbox) {
            $items = array_map(
                fn($c) => "if([{$source}({$c[0]})]='1'," . $this->quote($c[1]) . ",'')",
                $choices
            );
            return "concat_ws(', '," . implode(',', $items) . ')';
        }

        $items = array_map(
            fn($c) => "if([{$source}]=" . $this->quote($c[0]) . ',' . $this->quote($c[1]) . ",'')",
            $choices
        );
        return "concat_ws(''," . implode(',', $items) . ')';
    }

    /**
     * The nested logic v1.0.0 wrote for a single-choice source, e.g.
     *   if([sex]='1','Female',if([sex]='2','Male',''))
     * No longer written; only used to recognise v1.0.0 label fields whose
     * response options haven't changed since.
     *
     * @param array<int, array{0:string,1:string}> $choices
     */
    protected function buildNestedLogic(string $source, array $choices): string
    {
        $logic = "''";
        foreach (array_reverse($choices) as [$code, $label]) {
            $logic = "if([{$source}]=" . $this->quote($code) . ',' . $this->quote($label) . ",{$logic})";
        }
        return $logic;
    }

    /**
     * Turns a choice label (or code) into a calc string.
     *
     * HTML is removed (rich-text labels), entities are decoded, and line
     * breaks become spaces.
     *
     * No escaping is used: REDCap only reads \' inside a string from some
     * version after 17.0.0, and the module supports 14.6.4 on. Instead the
     * text is wrapped in whichever quote it doesn't contain, so
     * Child's parent becomes "Child's parent". Text with both kinds of
     * quote is split into parts that each lack one, joined with concat():
     * It's "fine" becomes concat("It's ",'"fine"').
     */
    protected function quote(string $text): string
    {
        $text = html_entity_decode(strip_tags($text), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = trim(preg_replace('/\s+/u', ' ', $text));

        $parts   = [];
        $current = '';
        foreach (preg_split('//u', $text, -1, PREG_SPLIT_NO_EMPTY) as $char) {
            $next = $current . $char;
            if (strpos($next, "'") !== false && strpos($next, '"') !== false) {
                $parts[] = $current;
                $current = $char;
            } else {
                $current = $next;
            }
        }
        $parts[] = $current;

        $quoted = array_map(
            fn($p) => (strpos($p, "'") === false) ? "'" . $p . "'" : '"' . $p . '"',
            $parts
        );

        return (count($quoted) === 1) ? $quoted[0] : 'concat(' . implode(',', $quoted) . ')';
    }

    // -------------------------------------------------------------------------
    // Reading and replacing the @CALCTEXT(...) block in an annotation
    // -------------------------------------------------------------------------

    /**
     * Finds the first @CALCTEXT(...) block in an annotation, matching
     * brackets and skipping any inside quoted strings (so a label like
     * 'Yes :)' doesn't end the block early).
     *
     * @return array{start:int, end:int, logic:string}|null start/end are the
     *         byte offsets of '@' and just after the closing ')'
     */
    protected function findCalctext(string $misc): ?array
    {
        if (!preg_match('/@CALCTEXT\s*\(/i', $misc, $m, PREG_OFFSET_CAPTURE)) return null;

        $start = $m[0][1];
        $open  = $start + strlen($m[0][0]);
        $len   = strlen($misc);
        $depth = 1;
        $quote = null;

        for ($i = $open; $i < $len; $i++) {
            $ch = $misc[$i];
            if ($quote !== null) {
                if ($ch === '\\') { $i++; continue; }
                if ($ch === $quote) $quote = null;
                continue;
            }
            if ($ch === "'" || $ch === '"') { $quote = $ch; continue; }
            if ($ch === '(') $depth++;
            if ($ch === ')' && --$depth === 0) {
                return ['start' => $start, 'end' => $i + 1, 'logic' => trim(substr($misc, $open, $i - $open))];
            }
        }

        return null;  // unbalanced: treat as no block
    }

    /**
     * Puts $logic into the annotation's @CALCTEXT(...) block, keeping
     * everything else (e.g. @HIDDEN, or other tags added by hand), or adds
     * a block if there isn't one.
     */
    protected function replaceCalctext(string $misc, string $logic): string
    {
        $block = $this->findCalctext($misc);
        $new   = '@CALCTEXT(' . $logic . ')';

        if ($block === null) return trim($misc . ' ' . $new);

        return substr($misc, 0, $block['start']) . $new . substr($misc, $block['end']);
    }
}
