<?php
namespace OSU\FixAllSql;

use ExternalModules\ExternalModules;
use REDCap;

require_once dirname(__FILE__) . '/../../classes/ExternalModules.php';

// Get module instance (prefix must match your folder name)
$module = ExternalModules::getModuleInstance('fix_all_sql');

// Simple helper to safely print arrays
function prettyPrint($arr) {
    echo '<pre style="background:#f5f5f5;padding:10px;border:1px solid #ccc;">';
    print_r($arr);
    echo '</pre>';
}

// Handle form submission
$action = $_POST['action'] ?? '';
$result = null;
$error = null;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        switch ($action) {
            case 'discover':
                $result = $module->discover(PROJECT_ID);
                break;
            case 'fix':
                $result = $module->fix(PROJECT_ID);
                break;
            default:
                $error = "Unknown action.";
        }
    } catch (\Exception $e) {
        $error = $e->getMessage();
    }
}

// Page header
echo "<h1>Fix All SQL</h1>";
echo "<p>Project-wide discovery and repair for SQL fields. Use with caution!</p>";

// Show any errors
if ($error) {
    echo "<div style='color:red;font-weight:bold;'>Error: {$error}</div>";
}

// Form with buttons
echo '<form method="post">';
echo '<button type="submit" name="action" value="discover">Discover SQL Issues</button> ';
echo '<button type="submit" name="action" value="fix">Fix SQL Issues</button>';
echo '</form>';

// Display results if present
if ($result) {
    echo "<h2>Results</h2>";
    prettyPrint($result);
}
