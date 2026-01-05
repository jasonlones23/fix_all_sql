<?php
namespace OSU\FixAllSql;

use ExternalModules\AbstractExternalModule;

class FixAllSql extends AbstractExternalModule
{
    /**
     * Fix All SQL: discovers and repairs SQL field values in bulk,
     * mirroring Rule H's "Fix All Calcs" workflow while leveraging Rule G logic for SQL enum evaluation.
     */
    const DEFAULT_SELECTION_MODE = "keep_if_valid";

    /** Dry-run (discover) */
    public function discover($project_id)
    {
        $this->guard($project_id);

        $scope = $this->scope($project_id);
        $this->log("=== Fix All SQL: Discover Start ===");
        $this->log("Scope: " . print_r($scope, true));

        $sqlFields = $this->sqlFields($project_id, $scope);
        $this->log("SQL Fields found: " . count($sqlFields));

        if (empty($sqlFields)) {
            $this->log("No SQL fields found for this project/scope.");
            return ["count" => 0, "sample" => [], "records" => []];
        }

        $batchInfo = $this->deriveBatching($project_id, count($sqlFields));
        $this->log("Batching info: " . print_r($batchInfo, true));

        // Discover discrepancies
        $result = $this->discoverList($project_id, $sqlFields, $scope, $batchInfo);

        $this->log("Discrepancies found: " . count($result["items"]));
        if (!empty($result["items"])) {
            foreach (array_slice($result["items"], 0, 10) as $d) { // first 10 sample
                $this->log("Discrepancy sample: " . print_r($d, true));
            }
        }

        $this->log("=== Fix All SQL: Discover End ===");

        return [
            "count" => $result["count"],
            "sample" => array_slice($result["items"], 0, 25),
            "records" => $result["records"],
        ];
    }

/** Fix (write) */
    public function fix($project_id)
    {
        $this->guard($project_id);

        if ($this->getProjectSetting("simulate_only")) {
            throw new \Exception("simulate_only is enabled—disable to perform writes.");
        }

        $scope     = $this->scope($project_id);
        $sqlFields = $this->sqlFields($project_id, $scope);
        $batchInfo = $this->deriveBatching($project_id, count($sqlFields));
        $discovered = $this->discoverList($project_id, $sqlFields, $scope, $batchInfo);

        $selection = $this->getProjectSetting("selection_mode")
            ?: self::DEFAULT_SELECTION_MODE;

        $maxBatch = (int) (
            $this->getProjectSetting("batch_size")
            ?: $batchInfo["batch_size"]
        );

        $Proj = $this->project();

        // ---- REPORT STRUCTURE ----
        $report = [
            'attempted' => 0,
            'fixed'     => 0,
            'unchanged' => 0,
            'locked'    => 0,
            'errors'    => 0,
            'details'   => []
        ];

        // ---- LOCKING ----
        $Locking = new \Locking();
        $Locking->findLocked($Proj, $discovered["records"]);
        $Locking->findLockedWholeRecord(PROJECT_ID, $discovered["records"]);

        foreach ($discovered["items"] as $d) {

            $report['attempted']++;

            $record   = $d['record'];
            $field    = $d['field'];
            $event_id = $d['event_id'];
            $instance = $d['instance'] ?: 1;

            $arm_id = $Proj->eventInfo[$event_id]['arm_id'] ?? null;

            $lockedWhole = isset($Locking->lockedWhole[$record][$arm_id]);
            $lockedField = isset(
                $Locking->locked[$record][$event_id][$instance][$field]
            );

            // ---- LOCK CHECK ----
            if ($lockedWhole || $lockedField) {
                $report['locked']++;
                $report['details'][] = [
                    'record' => $record,
                    'field'  => $field,
                    'status' => 'locked'
                ];
                continue;
            }

            // ---- RE-EVALUATE SQL ----
            $enum = $this->sqlEnumForContext(
                $Proj,
                $field,
                $d['raw_sql'],
                $record,
                $event_id,
                $instance
            );

            if (!$enum) {
                $report['unchanged']++;
                continue;
            }

            $expected = $this->pickValue($enum, $d['current'], $selection);

            // ---- NO CHANGE ----
            if ($expected === null || (string)$expected === (string)$d['current']) {
                $report['unchanged']++;
                $report['details'][] = [
                    'record' => $record,
                    'field'  => $field,
                    'status' => 'unchanged'
                ];
                continue;
            }

            // ---- EVENT NAME (SAFE) ----
            $event_name = $Proj->eventInfo[$event_id]['event_name'];

            // ---- SAVE ----
            $payload = [
                'record_id' => $record,
                $field      => $expected,
                'redcap_event_name' => $event_name
            ];

            $result = \REDCap::saveData(
                $project_id,
                'json',
                json_encode([$payload]),
                'overwrite'
            );

            if (!empty($result['errors'])) {
                $report['errors']++;
                $report['details'][] = [
                    'record' => $record,
                    'field'  => $field,
                    'status' => 'error',
                    'error'  => implode('; ', $result['errors'])
                ];
            } else {
                $report['fixed']++;
                $report['details'][] = [
                    'record'   => $record,
                    'field'    => $field,
                    'from'     => $d['current'],
                    'to'       => $expected,
                    'status'   => 'fixed'
                ];
            }

            if ($report['fixed'] >= $maxBatch) {
                break;
            }
        }

        $this->log("Fix All SQL summary: " . print_r($report, true));

        return $report;
    }

    /** --- Helpers --- */

    private function guard($project_id)
    {
        $rights = \REDCap::getUserRights(USERID);
        if (empty($rights[USERID]) || !$rights[USERID]["design"]) {
            throw new \Exception("Insufficient rights: design/admin required.");
        }
        if (!$this->getSystemSetting("enable_module")) {
            throw new \Exception("Module disabled by system setting.");
        }
    }
    private function scope($project_id)
    {
        $events = array_filter(
            array_map(
                "trim",
                explode(",", (string) $this->getProjectSetting("scope_events"))
            )
        );
        $instruments = array_filter(
            array_map(
                "trim",
                explode(
                    ",",
                    (string) $this->getProjectSetting("scope_instruments")
                )
            )
        );
        return ["events" => $events, "instruments" => $instruments];
    }
    private function project()
    {
        global $Proj;
        return $Proj;
    }

    /** Enumerate SQL fields safely using metadata array */
    private function sqlFields($project_id, $scope)
    {
        $Proj = $this->project();
        $fields = [];

        foreach ($Proj->metadata as $field => $meta) {

            // Respect instrument scope ONLY if provided
            if (!empty($scope['instruments']) && !in_array($meta['form_name'], $scope['instruments'])) {
                continue;
            }

            $raw = trim((string)($meta['element_enum'] ?? ''));
            if ($raw === '') continue;

            // Detect SQL reliably
            if (stripos($raw, 'select') !== 0) continue;

            $fields[] = [
                'field'   => $field,
                'form'    => $meta['form_name'],
                'raw_sql' => $raw
            ];
        }

        return $fields;
    }

    /** Batching strategy (mirrors Rule H for calc fields) */
    private function deriveBatching($project_id, $numSqlFields)
    {
        if ($numSqlFields > 300) {
            $batchSize = 5;
        } elseif ($numSqlFields > 30) {
            $batchSize = 20;
        } else {
            $batchSize = 100;
        }

        $recordCount = \Records::getRecordCount(PROJECT_ID);
        $maxThreshold = (int) $this->getSystemSetting("max_records_threshold");
        if ($maxThreshold && $recordCount > $maxThreshold) {
            throw new \Exception(
                "Safety cut-off: {$recordCount} > {$maxThreshold}"
            );
        }
        if ($recordCount > $batchSize) {
            $records = \Records::getRecordList(PROJECT_ID, null, true);
            $recordBatches = array_chunk($records, $batchSize);
        } else {
            $recordBatches = [ [] ]; // ALL records
        }
        return ["batch_size" => $batchSize, "record_batches" => $recordBatches];
    }

    private function getStoredValue($project_id, $record, $event_id, $field, $instance = null)
    {
        $Proj = $this->project();

        $isRepeating = !empty($Proj->repeatingFormsEvents);

        if (!$isRepeating) {
            $sql = "
                SELECT value
                FROM redcap_data
                WHERE project_id = ?
                AND record = ?
                AND event_id = ?
                AND field_name = ?
                AND instance IS NULL
                LIMIT 1
            ";
            return db_result(db_query($sql, [
                $project_id,
                $record,
                $event_id,
                $field
            ]), 0);
        }

        // Repeating project
        $instance = $instance ?: 1;

        $sql = "
            SELECT value
            FROM redcap_data
            WHERE project_id = ?
            AND record = ?
            AND event_id = ?
            AND field_name = ?
            AND instance = ?
            LIMIT 1
        ";

        return db_result(db_query($sql, [
            $project_id,
            $record,
            $event_id,
            $field,
            $instance
        ]), 0);
    }

    /*** Evaluate SQL field in context (Rule G-style)*/
    private function sqlEnumForContext($Proj, $field, $rawSql, $record, $event_id, $instance)
    {
        if (\Piping::containsSpecialTags($rawSql)) {
            return \getSqlFieldEnum(
                $rawSql,
                $Proj->project_id,
                $record,
                $event_id,
                $instance,
                null,
                null,
                $Proj->metadata[$field]["form_name"]
            );
        }

        return \getSqlFieldEnum($rawSql);
    }

    /*** Decide which value to write based on selection mode
    * Mirrors Rule H behavior, simplified for single-value SQL */
    private function pickValue($enum, $current, $mode)
    {
        if (!$enum) {
            return null;
        }

        $parsed = \parseEnum($enum);

        // Enforce SINGLE result
        if (count($parsed) !== 1) {
            return null;
        }

        $expected = (string) array_key_first($parsed);
        $current  = (string) $current;

        switch ($mode) {

            case 'always_replace':
                return $expected;

            case 'keep_if_valid':
            default:
                return ($current === $expected) ? null : $expected;
        }
    }

    /** Core discovery */
    private function discoverList($project_id, $sqlFields, $scope, $batchInfo)
    {
        $Proj = $this->project();
        $items = [];
        $recordsSeen = [];

        $records = \Records::getRecordList($project_id);

        foreach (array_keys($records) as $record) {
            $recordsSeen[] = $record;

            foreach ($Proj->eventInfo as $event_id => $eventMeta) {

                // Respect event scope ONLY if provided
                if (!empty($scope['events'])) {
                    $uen = $eventMeta['name'];
                    if (!in_array($uen, $scope['events'])) continue;
                }

                foreach ($sqlFields as $sf) {
                    $this->log("ENTER SQL FIELD LOOP record={$record} field={$sf['field']} event_id={$event_id}");
                    $field = $sf['field'];

                    // Field-event mismatch
                    if (!empty($Proj->metadata[$field]['event_id']) &&
                        $Proj->metadata[$field]['event_id'] != $event_id) {
                        continue;
                    }

                    // Evaluate SQL
                    $enum = $this->sqlEnumForContext(
                        $Proj,
                        $field,
                        $sf['raw_sql'],
                        $record,
                        $event_id,
                        null
                    );

                    if (!$enum) continue;

                    $parsed = parseEnum($enum);
                    if (count($parsed) !== 1) continue;

                    $expected = (string)array_key_first($parsed);

                    // Get stored value
                    $stored = $this->getStoredValue(
                        $project_id,
                        $record,
                        $event_id,
                        $field,
                        null
                    );

                    // Normalize
                    $stored   = ($stored === null) ? '' : (string)$stored;
                    $expected = (string)$expected;

                    // 🔍 DEBUG COMPARISON (ADD THESE)
                    $this->log("COMPARE record={$record} field={$field} event_id={$event_id}");
                    $this->log("  STORED   = " . var_export($stored, true));
                    $this->log("  EXPECTED = " . var_export($expected, true));

                    if ($stored !== $expected) {
                        $items[] = [
                            "record"   => $record,
                            "event_id" => $event_id,
                            "instance" => 1,
                            "field"    => $field,
                            "current"  => $stored,
                            "expected" => $expected,
                            "raw_sql"  => $sf["raw_sql"],
                            "form"     => $sf["form"],
                            "reason"   => $stored === '' ? 'empty' : 'mismatch'
                        ];
                    }
                }
            }
        }

        return [
            'count'   => count($items),
            'items'   => $items,
            'records' => array_values(array_unique($recordsSeen))
        ];
    }
}