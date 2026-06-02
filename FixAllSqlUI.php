<?php
namespace OSU\FixAllSql;

/** @var FixAllSql $module */

$action = $_POST['action'] ?? null;
$result = null;
$error  = null;

$displayLimit = 250;

/**
 * HTML escape helper
 */
$h = function ($value) {
    return htmlspecialchars((string)$value, ENT_QUOTES);
};

/**
 * Selected helper
 */
$selected = function ($current, $value) {
    return ((string)$current === (string)$value) ? 'selected' : '';
};

/**
 * Checked helper
 */
$checked = function ($value) {
    return !empty($value) ? 'checked' : '';
};

$recordOptionsHtml = '';
$allRecords = \Records::getRecordList(PROJECT_ID, null, true);
$selectedRecords = $_POST['specific_records'] ?? [];
if (!is_array($selectedRecords)) {
    $selectedRecords = [$selectedRecords];
}
$selectedRecords = array_map('strval', $selectedRecords);

foreach ($allRecords as $record) {
    $record = (string)$record;
    $isSelected = in_array($record, $selectedRecords, true) ? 'selected' : '';
    $recordOptionsHtml .= '<option value="' . $h($record) . '" ' . $isSelected . '>' . $h($record) . '</option>';
}

/**
 * Record picker HTML
 *
 * This tries a couple of common REDCap signatures for
 * Records::renderRecordListAutocompleteDropdown().
 *
 * If neither matches your local REDCap version, it falls back
 * to a plain text input automatically.
 */
$recordPickerHtml = '';

if (method_exists('\Records', 'renderRecordListAutocompleteDropdown')) {
    try {
        // Common pattern in some REDCap versions
        $recordPickerHtml = \Records::renderRecordListAutocompleteDropdown(PROJECT_ID, 'specific_record', $form['specific_record']);
    } catch (\Throwable $e1) {
        try {
            // Alternate pattern in some REDCap versions
            $recordPickerHtml = \Records::renderRecordListAutocompleteDropdown('specific_record', $form['specific_record']);
        } catch (\Throwable $e2) {
            $recordPickerHtml = '';
        }
    }
}

if ($recordPickerHtml === '') {
    $recordPickerHtml = '
        <input
            type="text"
            id="specific_record"
            name="specific_record"
            value="' . $h($form['specific_record']) . '"
            placeholder="Enter a record ID"
        >';
}

/**
 * Defaults from project settings
 *
 * Note:
 * We are no longer using a project-level simulate_only setting as the primary UI control.
 * Run mode is driven by the page itself.
 */
$defaults = [
    'record_limit'   => (string)$module->getProjectSetting('record_limit'),
    'selection_mode' => (string)$module->getProjectSetting('selection_mode'),
];

/**
 * Form values:
 * - posted values if submitted
 * - otherwise project defaults
 */
$form = [
    'scope_instruments' => $_POST['scope_instruments'] ?? '',
    'scope_events'      => $_POST['scope_events'] ?? '',
    'specific_records'  => is_array($_POST['specific_records'] ?? null) ? $_POST['specific_records'] : [],
    'selection_mode'    => $_POST['selection_mode'] ?? ($defaults['selection_mode'] ?: FixAllSql::DEFAULT_SELECTION_MODE),
    'run_mode'          => $_POST['run_mode'] ?? 'preview',
    'confirm_live_run'  => isset($_POST['confirm_live_run']) ? 1 : 0,
];

/**
 * Runtime overrides passed to the module
 *
 * run_mode drives simulate_only:
 * - preview => simulate_only = 1
 * - live    => simulate_only = 0
 */
$overrides = [
    'scope_instruments' => trim((string)$form['scope_instruments']),
    'scope_events'      => trim((string)$form['scope_events']),
    'specific_records'  => array_values(array_filter(array_map('strval', $form['specific_records']))),
    'selection_mode'    => trim((string)$form['selection_mode']),
    'simulate_only'     => (($form['run_mode'] ?? 'preview') === 'preview') ? 1 : 0,
];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        if ($action === 'discover') {
            $result = $module->discover(PROJECT_ID, $overrides);
        } elseif ($action === 'fix') {
            $runMode = $form['run_mode'] ?? 'preview';

            if ($runMode !== 'live') {
                throw new \Exception("Fix SQL Issues requires Live fix mode.");
            }

            if (empty($_POST['confirm_live_run'])) {
                throw new \Exception("Live fix requires confirmation. Check the confirmation box and try again.");
            }

            $result = $module->fix(PROJECT_ID, $overrides);
        }
    } catch (\Throwable $e) {
        $error = $e->getMessage();
    }
}

?>
<style>
    .fixallsql-wrap {
        max-width: 1400px;
    }

    .fixallsql-grid {
        display: grid;
        grid-template-columns: repeat(12, minmax(0, 1fr));
        gap: 12px;
        margin-bottom: 18px;
    }

    .fixallsql-card {
        background: #fff;
        border: 1px solid #d9d9d9;
        border-radius: 8px;
        padding: 14px 16px;
        margin-bottom: 16px;
    }

    .fixallsql-title {
        margin-top: 0;
        margin-bottom: 6px;
    }

    .fixallsql-subtitle {
        margin-top: 0;
        margin-bottom: 0;
        color: #555;
    }

    .fixallsql-field {
        grid-column: span 12;
    }

    .fixallsql-field.half {
        grid-column: span 6;
    }

    .fixallsql-field.third {
        grid-column: span 4;
    }

    .fixallsql-field.quarter {
        grid-column: span 3;
    }

    .fixallsql-field label {
        display: block;
        font-weight: 600;
        margin-bottom: 5px;
    }

    .fixallsql-field input[type="text"],
    .fixallsql-field input[type="number"],
    .fixallsql-field select {
        width: 100%;
        padding: 8px 10px;
        border: 1px solid #bbb;
        border-radius: 4px;
        background: #fff;
    }

    .fixallsql-help {
        display: block;
        margin-top: 5px;
        color: #666;
        font-size: 12px;
    }

    .fixallsql-actions {
        display: flex;
        flex-wrap: wrap;
        gap: 10px;
        align-items: center;
        margin-top: 12px;
    }

    .fixallsql-alert {
        padding: 12px 14px;
        border-radius: 6px;
        margin-bottom: 16px;
    }

    .fixallsql-alert-error {
        background: #fdeaea;
        border: 1px solid #e2a8a8;
        color: #8a1f1f;
    }

    .fixallsql-alert-info {
        background: #eef5ff;
        border: 1px solid #b8d1f3;
        color: #204d7a;
    }

    .fixallsql-summary {
        display: flex;
        flex-wrap: wrap;
        gap: 10px;
        margin: 12px 0 16px 0;
    }

    .fixallsql-badge {
        display: inline-block;
        padding: 8px 12px;
        border-radius: 999px;
        background: #f0f0f0;
        font-weight: 600;
    }

    .fixallsql-badge-secondary { background: #e9ecef; }
    .fixallsql-badge-success   { background: #d7f0dc; color: #1f6b2c; }
    .fixallsql-badge-warning   { background: #fff0cc; color: #8a6300; }
    .fixallsql-badge-danger    { background: #f8d7da; color: #842029; }
    .fixallsql-badge-info      { background: #dbeafe; color: #1d4f91; }

    .fixallsql-table-wrap {
        overflow-x: auto;
    }

    .fixallsql-table {
        width: 100%;
        border-collapse: collapse;
        background: #fff;
    }

    .fixallsql-table th,
    .fixallsql-table td {
        border: 1px solid #ddd;
        padding: 8px 10px;
        vertical-align: top;
        text-align: left;
    }

    .fixallsql-table th {
        background: #f5f5f5;
        font-weight: 700;
    }

    .fixallsql-status-fixed      { color: #1f6b2c; font-weight: 700; }
    .fixallsql-status-error      { color: #8a1f1f; font-weight: 700; }
    .fixallsql-status-manual     { color: #a66b00; font-weight: 700; }
    .fixallsql-status-locked     { color: #6b5b00; font-weight: 700; }
    .fixallsql-status-unchanged  { color: #555; font-weight: 700; }
    .fixallsql-status-unresolved { color: #7a2ea8; font-weight: 700; }

    .fixallsql-muted {
        color: #666;
    }

    .fixallsql-radio-group label {
        display: block;
        font-weight: normal;
        margin-bottom: 6px;
    }

    @media (max-width: 900px) {
        .fixallsql-field.half,
        .fixallsql-field.third,
        .fixallsql-field.quarter {
            grid-column: span 12;
        }
    }

    .fixallsql-field select[multiple] {
        min-height: 140px;
    }
</style>

<div class="fixallsql-wrap">

    <h3 class="fixallsql-title"><strong>Fix All SQL</strong></h3>
    <p class="fixallsql-subtitle">
        Project-wide discovery and repair for SQL fields, modeled after Data Quality Rule H.
        <strong>Use with caution.</strong>
    </p>

    <?php if ($error): ?>
        <div class="fixallsql-alert fixallsql-alert-error">
            <strong>Error:</strong> <?= $h($error) ?>
        </div>
    <?php endif; ?>

    <div class="fixallsql-card">
        <form method="post">
            <div class="fixallsql-grid">
                <div class="fixallsql-field half">
                    <label for="scope_instruments">Limit to instruments</label>
                    <input
                        type="text"
                        id="scope_instruments"
                        name="scope_instruments"
                        value="<?= $h($form['scope_instruments']) ?>"
                        placeholder="e.g. demographics, visit_form"
                    >
                    <span class="fixallsql-help">
                        Optional. Comma-separated instrument names.
                    </span>
                </div>

                <div class="fixallsql-field half">
                    <label for="scope_events">Limit to events</label>
                    <input
                        type="text"
                        id="scope_events"
                        name="scope_events"
                        value="<?= $h($form['scope_events']) ?>"
                        placeholder="e.g. baseline_arm_1, followup_arm_1"
                    >
                    <span class="fixallsql-help">
                        Optional. Comma-separated event names / unique event names.
                    </span>
                </div>
                            
                <div class="fixallsql-field quarter">
                    <label for="specific_records">Specific records</label>
                    <select
                        id="specific_records"
                        name="specific_records[]"
                        multiple="multiple"
                        style="width:100%;"
                    >
                        <?= $recordOptionsHtml ?>
                    </select>
                    <span class="fixallsql-help">
                        Optional. If one or more records are selected, only those records will be processed.
                    </span>
                </div>

                <div class="fixallsql-field quarter">
                    <label for="selection_mode">Selection mode</label>
                    <select id="selection_mode" name="selection_mode">
                        <option value="keep_if_valid" <?= $selected($form['selection_mode'], 'keep_if_valid') ?>>keep_if_valid</option>
                        <option value="first" <?= $selected($form['selection_mode'], 'first') ?>>first</option>
                        <option value="min" <?= $selected($form['selection_mode'], 'min') ?>>min</option>
                        <option value="max" <?= $selected($form['selection_mode'], 'max') ?>>max</option>
                        <option value="none" <?= $selected($form['selection_mode'], 'none') ?>>none</option>
                    </select>
                    <span class="fixallsql-help">
                        Used when SQL returns multiple possible values.
                    </span>
                </div>

                <div class="fixallsql-field quarter">
                    <label>Run mode</label>
                    <div class="fixallsql-radio-group">
                        <label>
                            <input type="radio" name="run_mode" value="preview" <?= (($form['run_mode'] === 'preview') ? 'checked' : '') ?>>
                            Preview only (dry-run)
                        </label>
                        <label>
                            <input type="radio" name="run_mode" value="live" <?= (($form['run_mode'] === 'live') ? 'checked' : '') ?>>
                            Live fix (writes data)
                        </label>
                    </div>
                    <span class="fixallsql-help">
                        Choose whether to preview discrepancies or run a live update.
                    </span>
                </div>

                <div class="fixallsql-field quarter">
                    <label>&nbsp;</label>
                    <?php if (($form['run_mode'] ?? 'preview') === 'live'): ?>
                        <label style="font-weight:normal;">
                            <input type="checkbox" name="confirm_live_run" value="1" <?= $checked($form['confirm_live_run']) ?>>
                            I understand live fix will write data
                        </label>
                        <span class="fixallsql-help">
                            Required before running a live fix.
                        </span>
                    <?php else: ?>
                        <span class="fixallsql-help">
                            Live-write confirmation is only required when Live fix is selected.
                        </span>
                    <?php endif; ?>
                </div>
            </div>

            <div class="fixallsql-actions">
                <button type="submit" name="action" value="discover" class="btn btn-secondary">
                    Discover SQL Issues
                </button>
                <button type="submit" name="action" value="fix" class="btn btn-danger">
                    Fix SQL Issues
                </button>
            </div>
        </form>
    </div>

    <?php if ($action === 'discover' && $result !== null): ?>
        <?php
            $sample = $result['sample'] ?? [];
            $shown  = array_slice($sample, 0, $displayLimit);
            $count  = (int)($result['count'] ?? 0);
        ?>
        <div class="fixallsql-card">
            <h4 style="margin-top:0;">Discover Results</h4>

            <div class="fixallsql-summary">
                <span class="fixallsql-badge fixallsql-badge-secondary">
                    Total discrepancies found: <?= $h($count) ?>
                </span>
                <span class="fixallsql-badge fixallsql-badge-info">
                    Records processed: <?= $h($result['records_scanned'] ?? 0) ?>
                </span>
                <span class="fixallsql-badge fixallsql-badge-info">
                    Rows displayed: <?= $h(count($shown)) ?>
                </span>
            </div>

            <?php if ($count === 0): ?>
                <p><strong>No discrepancies found.</strong></p>
            <?php else: ?>
                <?php if (count($sample) > $displayLimit): ?>
                    <p class="fixallsql-muted">
                        Showing the first <?= $h($displayLimit) ?> rows from the returned sample.
                    </p>
                <?php endif; ?>

                <div class="fixallsql-table-wrap">
                    <table class="fixallsql-table">
                        <thead>
                            <tr>
                                <th>Record</th>
                                <th>Event ID</th>
                                <th>Instance</th>
                                <th>Repeat Instrument</th>
                                <th>Field</th>
                                <th>Current</th>
                                <th>Expected</th>
                                <th>Status</th>
                                <th>Reason</th>
                                <th>Selection Reason</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($shown as $row): ?>
                                <?php
                                    $statusClass = '';
                                    $status = (string)($row['status'] ?? '');
                                    if ($status === 'unresolved') {
                                        $statusClass = 'fixallsql-status-unresolved';
                                    }
                                ?>
                                <tr>
                                    <td><?= $h($row['record'] ?? '') ?></td>
                                    <td><?= $h($row['event_id'] ?? '') ?></td>
                                    <td><?= $h($row['instance'] ?? '') ?></td>
                                    <td><?= $h($row['repeat_instrument'] ?? '') ?></td>
                                    <td><?= $h($row['field'] ?? '') ?></td>
                                    <td><?= $h($row['current'] ?? '') ?></td>
                                    <td><?= $h($row['expected'] ?? '') ?></td>
                                    <td class="<?= $h($statusClass) ?>"><?= $h($status) ?></td>
                                    <td><?= $h($row['reason'] ?? '') ?></td>
                                    <td><?= $h($row['selection_reason'] ?? '') ?></td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </div>
    <?php endif; ?>

    <?php if ($action === 'fix' && $result !== null): ?>
        <?php
            $details = $result['details'] ?? [];
            $shown   = array_slice($details, 0, $displayLimit);
        ?>
        <div class="fixallsql-card">
            <h4 style="margin-top:0;">Fix Results</h4>

            <div class="fixallsql-summary">
                <span class="fixallsql-badge fixallsql-badge-info">Records processed: <?= $h($result['records_scanned'] ?? 0) ?></span>
                <span class="fixallsql-badge fixallsql-badge-secondary">Attempted: <?= $h($result['attempted'] ?? 0) ?></span>
                <span class="fixallsql-badge fixallsql-badge-success">Fixed: <?= $h($result['fixed'] ?? 0) ?></span>
                <span class="fixallsql-badge fixallsql-badge-info">Unchanged: <?= $h($result['unchanged'] ?? 0) ?></span>
                <span class="fixallsql-badge fixallsql-badge-warning">Locked: <?= $h($result['locked'] ?? 0) ?></span>
                <span class="fixallsql-badge fixallsql-badge-warning">Manual: <?= $h($result['manual'] ?? 0) ?></span>
                <span class="fixallsql-badge fixallsql-badge-danger">Errors: <?= $h($result['errors'] ?? 0) ?></span>
            </div>

            <?php if (empty($details)): ?>
                <p><strong>No detail rows returned.</strong></p>
            <?php else: ?>
                <?php if (count($details) > $displayLimit): ?>
                    <p class="fixallsql-muted">
                        Showing the first <?= $h($displayLimit) ?> detail rows.
                    </p>
                <?php endif; ?>

                <div class="fixallsql-table-wrap">
                    <table class="fixallsql-table">
                        <thead>
                            <tr>
                                <th>Record</th>
                                <th>Event ID</th>
                                <th>Instance</th>
                                <th>Repeat Instrument</th>
                                <th>Field</th>
                                <th>From</th>
                                <th>To</th>
                                <th>Status</th>
                                <th>Reason / Error</th>
                                <th>Link</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($shown as $row): ?>
                                <?php
                                    $status = (string)($row['status'] ?? '');
                                    $statusClass = '';

                                    if ($status === 'fixed') {
                                        $statusClass = 'fixallsql-status-fixed';
                                    } elseif ($status === 'error') {
                                        $statusClass = 'fixallsql-status-error';
                                    } elseif ($status === 'manual') {
                                        $statusClass = 'fixallsql-status-manual';
                                    } elseif ($status === 'locked') {
                                        $statusClass = 'fixallsql-status-locked';
                                    } elseif ($status === 'unchanged') {
                                        $statusClass = 'fixallsql-status-unchanged';
                                    }

                                    $reasonText = $row['reason'] ?? $row['error'] ?? '';
                                ?>
                                <tr>
                                    <td><?= $h($row['record'] ?? '') ?></td>
                                    <td><?= $h($row['event_id'] ?? '') ?></td>
                                    <td><?= $h($row['instance'] ?? '') ?></td>
                                    <td><?= $h($row['repeat_instrument'] ?? '') ?></td>
                                    <td><?= $h($row['field'] ?? '') ?></td>
                                    <td><?= $h($row['from'] ?? $row['current'] ?? '') ?></td>
                                    <td><?= $h($row['to'] ?? $row['expected'] ?? '') ?></td>
                                    <td class="<?= $h($statusClass) ?>"><?= $h($status) ?></td>
                                    <td><?= $h($reasonText) ?></td>
                                    <td>
                                        <?php if (!empty($row['link'])): ?>
                                            <a href="<?= $h($row['link']) ?>" target="_blank">Open Record</a>
                                        <?php endif; ?>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </div>
    <?php endif; ?>
    
    <script>
    $(function () {
        if ($.fn.select2) {
            $('#specific_records').select2({
                width: '100%',
                placeholder: 'Select one or more records',
                allowClear: true
            });
        }
    });
    </script>

</div>
