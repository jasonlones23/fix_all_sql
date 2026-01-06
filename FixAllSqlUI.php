<?php
namespace OSU\FixAllSql;

use ExternalModules\ExternalModules;
use REDCap;

/** @var FixAllSql $module */
$module = ExternalModules::getModuleInstance('fix_all_sql');

$action = $_POST['action'] ?? null;
$result = null;
$error  = null;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        if ($action === 'discover') {
            $result = $module->discover(PROJECT_ID);
        } elseif ($action === 'fix') {
            $result = $module->fix(PROJECT_ID);
        }
    } catch (\Throwable $e) {
        $error = $e->getMessage();
    }
}

/* -----------------------------
 * Page Header
 * ----------------------------- */
echo "<div class='chklisthdr'>Fix All SQL</div>";
echo "<p>Project-wide discovery and fix for SQL fields. Use with caution.</p>";

if ($error) {
    echo "<div style='color:#a00;font-weight:bold;margin-bottom:10px;'>
            Error: " . htmlspecialchars($error) . "
          </div>";
}

/* -----------------------------
 * Action Buttons
 * ----------------------------- */
echo "<form method='post' style='margin-bottom:20px;'>
        <button type='submit' name='action' value='discover'>Discover SQL Issues</button>
        <button type='submit' name='action' value='fix'>Fix SQL Issues</button>
      </form>";

/* =============================
 * DISCOVER RESULTS
 * ============================= */
if ($action === 'discover' && !empty($result)) {

    echo "<h2>Discover Results</h2>";
    echo "<p><strong>Total discrepancies found:</strong> {$result['count']}</p>";

    if (!empty($result['sample'])) {

        echo "<table class='dataTable' style='width:100%;'>
                <thead>
                    <tr>
                        <th>Record</th>
                        <th>Field</th>
                        <th>Current</th>
                        <th>Expected</th>
                        <th>Reason</th>
                    </tr>
                </thead>
                <tbody>";

        foreach ($result['sample'] as $row) {
            echo "<tr>
                    <td>" . htmlspecialchars($row['record'] ?? '') . "</td>
                    <td>" . htmlspecialchars($row['field'] ?? '') . "</td>
                    <td>" . htmlspecialchars($row['current'] ?? '') . "</td>
                    <td>" . htmlspecialchars($row['expected'] ?? '') . "</td>
                    <td>" . htmlspecialchars($row['reason'] ?? '') . "</td>
                  </tr>";
        }

        echo "</tbody></table>";

    } else {
        echo "<p>No discrepancies found.</p>";
    }
}

/* =============================
 * FIX RESULTS
 * ============================= */
if ($action === 'fix' && !empty($result)) {

    echo "<h2>Fix Results</h2>";

    echo "<ul>
            <li><strong>Attempted:</strong> {$result['attempted']}</li>
            <li><strong>Fixed:</strong> {$result['fixed']}</li>
            <li><strong>Unchanged:</strong> {$result['unchanged']}</li>
            <li><strong>Locked:</strong> {$result['locked']}</li>
            <li><strong>Errors:</strong> {$result['errors']}</li>
          </ul>";

    if (!empty($result['details'])) {

        echo "<table class='dataTable' style='width:100%;'>
                <thead>
                    <tr>
                        <th>Record</th>
                        <th>Field</th>
                        <th>From</th>
                        <th>To</th>
                        <th>Status</th>
                        <th>Reason / Error</th>
                    </tr>
                </thead>
                <tbody>";

        foreach ($result['details'] as $row) {

            $status = htmlspecialchars($row['status'] ?? '');

            $style = '';
            if ($status === 'fixed') {
                $style = "style='color:green;font-weight:bold;'";
            } elseif ($status === 'error') {
                $style = "style='color:#a00;font-weight:bold;'";
            }

            echo "<tr>
                    <td>" . htmlspecialchars($row['record'] ?? '') . "</td>
                    <td>" . htmlspecialchars($row['field'] ?? '') . "</td>
                    <td>" . htmlspecialchars($row['from'] ?? $row['current'] ?? '') . "</td>
                    <td>" . htmlspecialchars($row['to'] ?? $row['expected'] ?? '') . "</td>
                    <td {$style}>{$status}</td>
                    <td>" . htmlspecialchars($row['reason'] ?? $row['error'] ?? '') . "</td>
                  </tr>";
        }

        echo "</tbody></table>";
    }
}