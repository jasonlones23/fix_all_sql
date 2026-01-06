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
echo "<h3>Project-wide discovery and fix for SQL fields. <strong>Use with caution.</strong></h3>";

if ($error) {
    echo "<div style='color:#a00;font-weight:bold;margin-bottom:10px;'>
            Error: " . htmlspecialchars($error) . "
          </div>";
}

/* -----------------------------
 * Action Buttons
 * ----------------------------- */
echo "<br>
       <div class='card'>
        <form method='post' style='margin-bottom:20px;'>
            <button type='submit' name='action' value='discover' class='btn btn-secondary btn-lg'>Discover SQL Issues</button>
            <button type='submit' name='action' value='fix' class='btn btn-danger btn-lg'>Fix SQL Issues</button>
        </form>
       <div>
      <br>";

/* =============================
 * DISCOVER RESULTS
 * ============================= */
if ($action === 'discover' && !empty($result)) {

    echo "<h2><strong>Discover Results</strong></h2>";
    echo "<h2><strong>Total discrepancies found:</strong> {$result['count']}</h2>";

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
        echo "<h3>No discrepancies found.</h3>";
    }
}

/* =============================
 * FIX RESULTS
 * ============================= */
if ($action === 'fix' && !empty($result)) {

    echo "<h2>Fix Results</h2>";

    echo "<ul class='list-group'>
            <li class='list-group-item d-flex justify-content-around'><strong>Attempted:</strong> <span class='badge bg-secondary rounded-pill'>{$result['attempted']}</span></li>
            <li class='list-group-item d-flex justify-content-around'><strong>Fixed:</strong> <span class='badge bg-secondary rounded-pill'>{$result['fixed']}</span></li>
            <li class='list-group-item d-flex justify-content-around'><strong>Unchanged:</strong> <span class='badge bg-secondary rounded-pill'>{$result['unchanged']}</span></li>
            <li class='list-group-item d-flex justify-content-around'><strong>Locked:</strong> <span class='badge bg-secondary rounded-pill'>{$result['locked']}</span></li>
            <li class='list-group-item d-flex justify-content-around'><strong>Errors:</strong> <span class='badge bg-secondary rounded-pill'>{$result['errors']}</span></li>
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