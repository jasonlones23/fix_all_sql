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
echo "<div class='card' style='width: 18rem;'>Fix All SQL</div>";
echo "<div class='card-body'>
        <div class='card-title'>Project-wide discovery and fix for SQL fields. <strong>Use with caution.</strong></div></div>";

if ($error) {
    echo "<div style='color:#a00;font-weight:bold;margin-bottom:10px;'>
            Error: " . htmlspecialchars($error) . "
          </div>";
}

/* -----------------------------
 * Action Buttons
 * ----------------------------- */
echo "<form method='post' style='margin-bottom:20px;'>
        <button type='submit' name='action' value='discover' class='btn btn-outline-primary me-2'>Discover SQL Issues</button>
        <button type='submit' name='action' value='fix' class='btn btn-outline-danger'>Fix SQL Issues</button>
      </form>";

/* =============================
 * DISCOVER RESULTS
 * ============================= */
if ($action === 'discover' && !empty($result)) {

    echo "<div class='card border-secondary mb-3'>
            <div class='card-header bg-light'><strong>Discover Results</strong></div></div>";
    echo "<div class='card-body'>
             <div class='card-title'><strong>Total discrepancies found:</strong> {$result['count']}</div></div>";

    if (!empty($result['sample'])) {

        echo "<table class='dataTable table-striped' style='width:100%;'>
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

    echo "<div class='card' style='width: 18rem;'>
            <div class='card-header'><strong>Fix Results</strong></div></div>";

    echo "<ul class='list-group list-group-flush'>
            <li class='list-group-item'><strong>Attempted:</strong> {$result['attempted']}</li>
            <li class='list-group-item'><strong>Fixed:</strong> {$result['fixed']}</li>
            <li class='list-group-item'><strong>Unchanged:</strong> {$result['unchanged']}</li>
            <li class='list-group-item'><strong>Locked:</strong> {$result['locked']}</li>
            <li class='list-group-item'><strong>Errors:</strong> {$result['errors']}</li>
          </ul>";

    if (!empty($result['details'])) {

        echo "<table class='dataTable table-striped' style='width:100%;'>
                <thead>
                    <tr>
                        <th scope='col'>Record</th>
                        <th scope='col'>Field</th>
                        <th scope='col'>From</th>
                        <th scope='col'>To</th>
                        <th scope='col'>Status</th>
                        <th scope='col'>Reason / Error</th>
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

            echo "<tr scope='row'>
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