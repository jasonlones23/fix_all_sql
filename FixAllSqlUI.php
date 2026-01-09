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
echo "<h3><strong>Fix All SQL</strong></h3>";
echo "<h5>Project-wide discovery and fix for SQL fields. <strong>Use with caution.</strong></h5>";

if ($error) {
    echo "<div style='color:#a00;font-weight:bold;margin-bottom:10px;'>
            Error: " . htmlspecialchars($error) . "
          </div>";
}

/* -----------------------------
 * Action Buttons
 * ----------------------------- */
echo "<br>
        <form method='post' style='margin-bottom:20px;'>
            <button type='submit' name='action' value='discover' class='btn btn-secondary btn-lg'>Discover SQL Issues</button>
            <button type='submit' name='action' value='fix' class='btn btn-danger btn-lg'>Fix SQL Issues</button>
        </form>
      <br>";

/* =============================
 * DISCOVER RESULTS
 * ============================= */
if ($action === 'discover' && !empty($result)) {

    echo "<h5><strong>Discover Results</strong></h5>";
    echo "<span><strong>Total discrepancies found:</strong></span> <span class='badge bg-secondary rounded-pill'>{$result['count']}</span>";

    if (!empty($result['sample'])) {

        echo "<table class='dataTable table-light table-striped' style='width:100%;'>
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
        echo "<h1>No discrepancies found.</h1>";
    }
}

/* =============================
 * FIX RESULTS
 * ============================= */
if ($action === 'fix' && !empty($result)) {

    echo "<h5>Fix Results</h5>";

    echo "<ul class='list-group'>
            <li class='list-group-item'><strong>Attempted:</strong> <span class='badge bg-secondary rounded-pill'>{$result['attempted']}</span></li>
            <li class='list-group-item'><strong>Fixed:</strong> <span class='badge bg-secondary rounded-pill'>{$result['fixed']}</span></li>
            <li class='list-group-item'><strong>Errors:</strong> <span class='badge bg-secondary rounded-pill'>{$result['errors']}</span></li>
          </ul>";

    if (!empty($result['details'])) {

        echo "<table class='dataTable table-light table-striped' style='width:100%;'>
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
            } elseif ($status === 'manual') {
                $style = "style='color:orange;font-weight:bold;'";
            }
            
            echo "<tr>
                    <td>" . htmlspecialchars($row['record'] ?? '') . "</td>
                    <td>" . htmlspecialchars($row['field'] ?? '') . "</td>
                    <td>" . htmlspecialchars($row['from'] ?? $row['current'] ?? '') . "</td>
                    <td>" . htmlspecialchars($row['to'] ?? $row['expected'] ?? '') . "</td>
                    <td {$style}>{$status}</td>
                    <td>
                        <?php
                            // Show manual fix link if present
                            if (!empty($row['link']) && $row['status'] === 'manual') {
                                echo '<a href="' . htmlspecialchars($row['link']) . '" target="_blank">Open Record</a>';
                                if (!empty($row['expected'])) {
                                    echo ' (Expected: ' . htmlspecialchars($row['expected']) . ')';
                                }
                            } else {
                                // fallback to existing reason/error text
                                echo htmlspecialchars($row['reason'] ?? $row['error'] ?? '');
                            }
                        ?>
                        </td>
                  </tr>";
        }

        echo "</tbody></table>";
    }
}