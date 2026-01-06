<?php
namespace OSU\FixAllSql;

use ExternalModules\ExternalModules;
use REDCap;

$module = ExternalModules::getModuleInstance('fix_all_sql');

$action = $_POST['action'] ?? '';
$result = null;
$error  = null;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        if ($action === 'discover') {
            $result = $module->discover(PROJECT_ID);
        } elseif ($action === 'fix') {
            $result = $module->fix(PROJECT_ID);
        } else {
            $error = 'Unknown action.';
        }
    } catch (\Throwable $e) {
        $error = $e->getMessage();
    }
}

echo "<h1>Fix All SQL</h1>";
echo "<p>Project-wide discovery and repair for SQL fields. Use with caution.</p>";

if ($error) {
    echo "<div style='color:#a00;font-weight:bold;margin-bottom:10px;'>Error: {$error}</div>";
}
?>

<form method="post" style="margin-bottom:20px;">
    <button type="submit" name="action" value="discover">Discover SQL Issues</button>
    <button type="submit" name="action" value="fix"
        onclick="return confirm('Are you sure you want to fix SQL issues? This will modify data.');">
        Fix SQL Issues
    </button>
</form>

<?php
if (!$result) {
    return;
}

/**
 * ---------------------------
 * Summary Panel
 * ---------------------------
 */
$summaryKeys = [
    'attempted', 'fixed', 'unchanged', 'locked', 'errors'
];

echo "<h2>Summary</h2>";
echo "<table class='dataTable' style='width:400px'>";
echo "<thead><tr><th>Metric</th><th>Count</th></tr></thead><tbody>";

foreach ($summaryKeys as $key) {
    if (isset($result[$key])) {
        echo "<tr><td>{$key}</td><td>{$result[$key]}</td></tr>";
    }
}

echo "</tbody></table>";

/**
 * ---------------------------
 * Detailed Results Table
 * ---------------------------
 */
if (!empty($result['details']) && is_array($result['details'])) {

    echo "<h2>Details</h2>";
    echo "<table class='dataTable' style='width:100%'>";
    echo "<thead>
            <tr>
                <th>Record</th>
                <th>Field</th>
                <th>From</th>
                <th>To / Expected</th>
                <th>Status</th>
                <th>Reason / Error</th>
            </tr>
          </thead>
          <tbody>";

    foreach ($result['details'] as $row) {

        $record = htmlspecialchars($row['record'] ?? '');
        $field  = htmlspecialchars($row['field'] ?? '');
        $from   = htmlspecialchars($row['from'] ?? $row['current'] ?? '');
        $to     = htmlspecialchars($row['to'] ?? $row['expected'] ?? '');
        $status = htmlspecialchars($row['status'] ?? '');
        $reason = htmlspecialchars($row['reason'] ?? $row['error'] ?? '');

        $statusStyle = '';
        if ($status === 'fixed') {
            $statusStyle = "style='color:green;font-weight:bold;'";
        } elseif ($status === 'error') {
            $statusStyle = "style='color:#a00;font-weight:bold;'";
        }

        echo "<tr>
                <td>{$record}</td>
                <td>{$field}</td>
                <td>{$from}</td>
                <td>{$to}</td>
                <td {$statusStyle}>{$status}</td>
                <td>{$reason}</td>
              </tr>";
    }

    echo "</tbody></table>";
}