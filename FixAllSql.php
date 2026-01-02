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

        $simulate = $this->getProjectSetting("simulate_only");
        $scope = $this->scope($project_id);

        // Get SQL fields and batch info
        $sqlFields = $this->sqlFields($project_id, $scope);
        $batchInfo = $this->deriveBatching($project_id, count($sqlFields));

        // Discover discrepancies
        $discovered = $this->discoverList($project_id, $sqlFields, $scope, $batchInfo);

        $report['attempted']++;

        if ($expected === null || $expected === $d["current"]) {
            $report['unchanged']++;
            $report['details'][] = [
                'record' => $d['record'],
                'field'  => $d['field'],
                'status' => 'unchanged'
            ];
            continue;
        }

        if ($lockedWhole || $lockedField) {
            $report['locked']++;
            $report['details'][] = [
                'record' => $d['record'],
                'field'  => $d['field'],
                'status' => 'locked'
            ];
            $this->log("Skipped due to lock.");
            continue;
        }

        $fixed = 0;
        $errors = [];
        $Proj = $this->project();

        foreach ($discovered["items"] as $item) {
            $record   = $item["record"];
            $event_id = $item["event_id"];
            $instance = $item["instance"];
            $field    = $item["field"];
            $expected = $item["expected"];
            $current  = $item["current"];

            $this->log("Processing record {$record}, field {$field} (current='{$current}', expected='{$expected}')");

            if ($simulate) {
                $this->log("[SIMULATE] Would update {$field} for record {$record}");
                $fixed++;
                continue;
            }

            // Build payload for REDCap::saveData
            $payload = [
                "record_id" => $record,
                $field      => $expected,
                "redcap_event_name" => $Proj->getUniqueEventNames()[$event_id] ?? ''
            ];

            $result = \REDCap::saveData($project_id, "json", json_encode([$payload]), "overwrite");

            if (!empty($result["errors"])) {

                $errorText = implode("; ", $result["errors"]);

                if (stripos($errorText, 'not a valid category') !== false) {
                    $report['invalid']++;
                    $status = 'invalid_category';
                } else {
                    $status = 'error';
                }

                $report['errors'][] = [
                    'record' => $d['record'],
                    'field'  => $d['field'],
                    'error'  => $errorText
                ];

                $report['details'][] = [
                    'record'   => $d['record'],
                    'field'    => $d['field'],
                    'status'   => $status,
                    'expected' => $expected
                ];

                $this->log("Save failed: {$errorText}");
            } else {
                $report['fixed']++;
                $report['details'][] = [
                    'record'   => $d['record'],
                    'field'    => $d['field'],
                    'status'   => 'fixed',
                    'value'    => $expected
                ];

                $this->log(
                    "Fixed SQL: {$d['record']} {$d['field']} => {$expected}"
                );
            }
        }

        $this->log("Fix run complete: " . print_r($report, true));

        return [
            'summary' => [
                'attempted' => $report['attempted'],
                'fixed'     => $report['fixed'],
                'unchanged' => $report['unchanged'],
                'locked'    => $report['locked'],
                'invalid'   => $report['invalid'],
                'errors'    => count($report['errors']),
                'remaining' => max(0, $discovered['count'] - $report['fixed'])
            ],
            'errors'  => $report['errors'],
            'details' => $report['details']
        ];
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
        $instance = ($instance === '' || $instance === null) ? 1 : (int)$instance;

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

        return \db_result(\db_query(
            $sql,
            [$project_id, $record, $event_id, $field, $instance]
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

    /** Core discovery */
    private function discoverList($project_id, $sqlFields, $scope, $batchInfo)
    {
        $Proj = $this->project();
        $items = [];
        $allRecords = [];

        // Enumerate records
        foreach ($batchInfo["record_batches"] as $batch) {

            $records = empty($batch)
                ? \Records::getRecordList(PROJECT_ID, null, true)
                : $batch;

            foreach ($records as $record) {
                $allRecords[] = $record;

                foreach ($Proj->eventInfo as $event_id => $eventMeta) {

                    // Respect event scope if provided
                    if (!empty($scope["events"])) {
                        $uen = $Proj->getUniqueEventName($event_id);
                        if (!in_array($uen, $scope["events"])) {
                            continue;
                        }
                    }

                    foreach ($sqlFields as $sf) {
                        $field = $sf["field"];

                        if (!isset($Proj->metadata[$field])) {
                            continue;
                        }

                        $fieldEvent = $Proj->metadata[$field]['event_id'] ?? null;
                        if ($fieldEvent && $fieldEvent != $event_id) {
                            continue;
                        }

                        if (!empty($Proj->metadata[$field]['repeat_instrument'])) {
                            $this->log("Skipping repeating field {$field}");
                            continue;
                        }

                        // Evaluate SQL (Rule G)
                        $enum = $this->sqlEnumForContext(
                            $Proj,
                            $field,
                            $sf["raw_sql"],
                            $record,
                            $event_id,
                            1
                        );

                        $this->log("SQL ENUM for {$field} record={$record} event={$event_id}: " . var_export($enum, true));
                        $this->log("SKIP {$field} reason=empty_enum");

                        if (!$enum) {
                            continue;
                        }

                        $parsed = \parseEnum($enum);

                        // Enforce SINGLE result
                        if (count($parsed) !== 1) {
                            $this->log("Skipping {$field}: SQL returned " . count($parsed) . " results");
                            continue;
                        }

                        $expected = array_key_first($parsed);

                        // Get STORED value (not getData)
                        $stored = $this->getStoredValue(
                            $project_id,
                            $record,
                            $event_id,
                            $field,
                            1
                        );

                        // Normalize
                        $stored = ($stored === null) ? '' : (string)$stored;
                        $expected = (string)$expected;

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

                            $this->log(
                                "DISCOVERED: {$record} {$field} stored='{$stored}' expected='{$expected}'"
                            );
                        }
                    }
                }
            }
        }

        return [
            "count"   => count($items),
            "items"   => $items,
            "records" => array_values(array_unique($allRecords))
        ];
    }
}