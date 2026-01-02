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
        $metadata = \REDCap::getDataDictionary($project_id, "array");

        if (empty($metadata) || !is_array($metadata)) {
            $this->log("No metadata returned for project {$project_id}");
            return [];
        }

        $list = [];

        foreach ($metadata as $field => $rec) {

            // Trim raw SQL/calculations
            $raw = trim((string) ($rec['select_choices_or_calculations'] ?? ''));

            // Detect Dynamic SQL (Rule G / Rule H compatible)
            $isSql = stripos($raw, "select ") === 0 || \Piping::containsSpecialTags($raw);

            if (!$isSql) {
                continue;
            }

            // Respect instrument scope
            if (!empty($scope['instruments']) && !in_array($rec['form_name'], $scope['instruments'])) {
                continue;
            }

            $list[] = [
                'field'   => $field,
                'form'    => $rec['form_name'],
                'raw_sql' => $raw,
            ];

            $this->log("SQL field detected: {$field} (form={$rec['form_name']})");
        }

        $this->log("Total SQL fields found: " . count($list));

        return $list;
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
            $recordBatches = [null]; // ALL records
        }
        return ["batch_size" => $batchSize, "record_batches" => $recordBatches];
    }

    private function getStoredValue($project_id, $record, $event_id, $field, $instance)
    {
        $Proj = $this->project();

        // Determine correct instance for non-repeating projects
        if (empty($Proj->repeatingFormsEvents)) {
            $instance = null;
        } elseif ($instance === '' || $instance === null) {
            $instance = 1;
        }

        $sql = "
            SELECT value
            FROM redcap_data
            WHERE project_id = ?
            AND record = ?
            AND event_id = ?
            AND field_name = ?
            AND (
                    (? IS NULL AND instance IS NULL)
                OR (? IS NOT NULL AND instance = ?)
            )
            LIMIT 1
        ";

        return \db_result(\db_query(
            $sql,
            [$project_id, $record, $event_id, $field, $instance, $instance, $instance]
        ), 0);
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
        $allRecords = [];

        foreach ($batchInfo["record_batches"] as $batch) {

            $records = empty($batch)
                ? \Records::getRecordList(PROJECT_ID, null, true)
                : $batch;

            foreach ($records as $record) {
                $allRecords[] = $record;

                foreach ($Proj->eventInfo as $event_id => $eventMeta) {

                    // ---- EVENT SCOPE FILTER ----
                    if (!empty($scope["events"])) {
                        $uen = $Proj->getUniqueEventNames()[$event_id] ?? null;
                        if (!$uen || !in_array($uen, $scope["events"])) {
                            continue;
                        }
                    }

                    foreach ($sqlFields as $sf) {

                        $field = $sf['field'];
                        $form  = $sf['form'];

                        // ---- METADATA SAFETY ----
                        if (!isset($Proj->metadata[$field])) {
                            continue;
                        }

                        // ---- RULE H GATE: FORM MUST BE ON EVENT ----
                        if (
                            !isset($Proj->eventsForms[$event_id]) ||
                            !in_array($form, $Proj->eventsForms[$event_id])
                        ) {
                            continue;
                        }

                        // ---- SKIP REPEATING FIELDS (for now) ----
                        if (!empty($Proj->metadata[$field]['repeat_instrument'])) {
                            $this->log("Skipping repeating field {$field}");
                            continue;
                        }

                        // ---- SQL EVALUATION (RULE G STYLE) ----
                        $enum = $this->sqlEnumForContext(
                            $Proj,
                            $field,
                            $sf['raw_sql'],
                            $record,
                            $event_id,
                            1
                        );

                        if (!$enum) {
                            continue;
                        }

                        $parsed = \parseEnum($enum);

                        // ---- SINGLE VALUE ENFORCEMENT ----
                        if (count($parsed) !== 1) {
                            $this->log("Skipping {$field}: SQL returned " . count($parsed) . " values");
                            continue;
                        }

                        $expected = (string) array_key_first($parsed);

                        // ---- STORED VALUE ----
                        $stored = $this->getStoredValue(
                            $project_id,
                            $record,
                            $event_id,
                            $field,
                            null
                        );

                        $stored = ($stored === null) ? '' : (string) $stored;

                        // ---- COMPARE ----
                        if ($stored !== $expected) {

                            $items[] = [
                                'record'   => $record,
                                'event_id' => $event_id,
                                'instance' => 1,
                                'field'    => $field,
                                'current'  => $stored,
                                'expected' => $expected,
                                'raw_sql'  => $sf['raw_sql'],
                                'form'     => $form,
                                'reason'   => ($stored === '') ? 'empty' : 'mismatch'
                            ];

                            $this->log(
                                "DISCOVERED: {$record} {$field} event={$event_id} stored='{$stored}' expected='{$expected}'"
                            );
                        }
                    }
                }
            }
        }

        return [
            'count'   => count($items),
            'items'   => $items,
            'records' => array_values(array_unique($allRecords))
        ];
    }
}