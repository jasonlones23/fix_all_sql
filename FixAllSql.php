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
    $this->log("SQL Fields found: " . print_r($sqlFields, true));

    if (empty($sqlFields)) {
        $this->log("No SQL fields found for this project/scope.");
        return ["count" => 0, "sample" => [], "records" => []];
    }

    $batchInfo = $this->deriveBatching($project_id, count($sqlFields));
    $this->log("Batching info: " . print_r($batchInfo, true));

    $result = $this->discoverList($project_id, $sqlFields, $scope, $batchInfo);

    $this->log("Discrepancies found: " . count($result["items"]));
    if (!empty($result["items"])) {
        foreach (array_slice($result["items"], 0, 10) as $d) { // sample first 10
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
        throw new \Exception(
            "simulate_only is enabled—disable to perform writes."
        );
    }

    $scope = $this->scope($project_id);
    $sqlFields = $this->sqlFields($project_id, $scope);
    $batchInfo = $this->deriveBatching($project_id, count($sqlFields));
    $discovered = $this->discoverList(
        $project_id,
        $sqlFields,
        $scope,
        $batchInfo
    );
    $selection =
        $this->getProjectSetting("selection_mode") ?:
        self::DEFAULT_SELECTION_MODE;
    $maxBatch =
        (int) ($this->getProjectSetting("batch_size") ?:
        $batchInfo["batch_size"]);

    $fixed = 0;
    $errors = [];
    $Proj = $this->project();
    $Locking = new \Locking();
    $Locking->findLocked($Proj, $discovered["records"]);
    $Locking->findLockedWholeRecord(PROJECT_ID, $discovered["records"]);

    foreach ($discovered["items"] as $d) {
        $this->log("Evaluating record {$d['record']}, field {$d['field']}, event {$d['event_id']}, instance {$d['instance']}");

        $arm_id = $Proj->eventInfo[$d["event_id"]]["arm_id"] ?? null;
        $lock_instance = $d["instance"] == "" ? 1 : $d["instance"];
        $lockedWhole = isset($Locking->lockedWhole[$d['record']][$arm_id]);
        $lockedField = isset(
            $Locking->locked[$d['record']][$d['event_id']][$lock_instance][$d['field']]
        );
        if ($lockedWhole || $lockedField) {
            $errors[] = [
                "record" => $d["record"],
                "field" => $d["field"],
                "error" => "Locked; skipped",
            ];
            $this->log("Skipped due to lock.");
            continue;
        }

        $enum = $this->sqlEnumForContext(
            $Proj,
            $d["field"],
            $d["raw_sql"],
            $d["record"],
            $d["event_id"],
            $d["instance"]
        );
        $expected = $this->pickValue($enum, $d["current"], $selection);

        $this->log("Current value: " . var_export($d["current"], true));
        $this->log("Expected value: " . var_export($expected, true));

        if ($expected === null || $expected === $d["current"]) {
            $this->log("No change needed for this field.");
            continue;
        }

        $payload = [
            "record_id" => $d["record"],
            $d["field"] => $expected,
            "redcap_event_name" => $Proj->getUniqueEventName($d["event_id"]),
        ];
        $result = \REDCap::saveData(
            $project_id,
            "json",
            json_encode([$payload]),
            "overwrite"
        );
        if (!empty($result["errors"])) {
            $errors[] = [
                "record" => $d["record"],
                "field" => $d["field"],
                "error" => implode("; ", $result["errors"]),
            ];
            $this->log("Error saving data: " . implode("; ", $result["errors"]));
        } else {
            $fixed++;
            $this->log(
                "Fixed SQL: {$d['record']} [{$payload['redcap_event_name']}] {$d['field']} => {$expected}"
            );
        }

        if ($fixed >= $maxBatch) {
            $this->log("Reached batch limit of {$maxBatch}, stopping.");
            break;
        }
    }

    $this->log("Fix run complete: {$fixed} fields fixed, " . count($errors) . " errors.");

    return ["fixed" => $fixed, "errors" => $errors, "remaining" => max(0, $discovered["count"] - $fixed)];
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

    /** Enumerate SQL fields */
    private
    function sqlFields($project_id, $scope) {
        $ddCsv = \REDCap::getDataDictionary($project_id, "csv");
        $list = [];
        $fp = fopen("php://temp", "r+");
        fwrite($fp, $ddCsv);
        rewind($fp);
        $header = fgetcsv($fp);
        while (($row = fgetcsv($fp)) !== false) {
            $rec = array_combine($header, $row);

            $raw = trim((string) $rec["select_choices_or_calculations"]);

            // Detect Dynamic SQL (Rule G / Rule H compatible)
            $isSql =
                stripos($raw, "select ") === 0 || \Piping::containsSpecialTags($raw);

            if (!$isSql) {
                continue;
            }

            if (
                !empty($scope["instruments"]) &&
                !in_array($rec["form_name"], $scope["instruments"])
            ) {
                continue;
            }

            $list[] = [
                "field" => $rec["field_name"],
                "form" => $rec["form_name"],
                "raw_sql" => $raw,
            ];
        }

        fclose($fp);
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

    /** Core discovery */
    private function discoverList($project_id, $sqlFields, $scope, $batchInfo)
    {
        $Proj = $this->project();
        $items = [];
        $allRecords = [];
        $fieldNames = array_column($sqlFields, "field");

        foreach ($batchInfo["record_batches"] as $batch) {
            $data = \Records::getData(
                $this->log("DEBUG getData() returned records: " . count($data));
                "array",
                $batch,
                $fieldNames,
                [],
                null,
                false,
                false,
                false,
                "",
                false,
                false,
                false,
                false,
                false,
                [],
                false,
                false,
                false,
                false,
                false,
                false,
                "EVENT",
                false,
                false,
                false,
                true
            );

            foreach ($data as $record => $eventData) {
                $allRecords[] = $record;
                foreach (array_keys($eventData) as $event_id0) {
                    $eventNormalized =
                        $event_id0 === "repeat_instances"
                            ? $eventData["repeat_instances"]
                            : [
                                $event_id0 => [
                                    "" => [0 => $eventData[$event_id0]],
                                ],
                            ];
                    foreach ($eventNormalized as $event_id => $data1) {
                        foreach ($data1 as $repeat_instrument => $data2) {
                            foreach ($data2 as $instance => $row) {
                                foreach ($sqlFields as $sf) {
                                    $field = $sf["field"];
                                    if (!array_key_exists($field, $row)) {
                                        continue;
                                    }

                                    $enum = $this->sqlEnumForContext(
                                        $Proj,
                                        $field,
                                        $sf["raw_sql"],
                                        $record,
                                        $event_id,
                                        $instance
                                    );
                                    $current = is_array($row[$field])
                                        ? $row[$field]
                                        : (string) $row[$field];
                                    $expected = $this->pickValue(
                                        $enum,
                                        $current,
                                        $this->getProjectSetting(
                                            "selection_mode"
                                        ) ?:
                                        self::DEFAULT_SELECTION_MODE
                                    );
                                    if ($expected === null) {
                                        continue;
                                    }
                                    if ($current !== $expected) {
                                        $items[] = [
                                            "record" => $record,
                                            "event_id" => $event_id,
                                            "instance" => $instance,
                                            "field" => $field,
                                            "current" => $current,
                                            "expected" => $expected,
                                            "raw_sql" => $sf["raw_sql"],
                                            "form" => $sf["form"],
                                        ];
                                    }
                                }
                            }
                        }
                    }
                }
            }
            unset($data);
        }

        return [
            "count" => count($items),
            "items" => $items,
            "records" => array_values(array_unique($allRecords)),
        ];
    }

    /** Rule G-style SQL enum evaluation */
    private function sqlEnumForContext(
        $Proj,
        $field,
        $rawSql,
        $record,
        $event_id,
        $instance
    ) {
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

    /** Selection policy for multi-result SQL */
    private function pickValue($enumString, $current, $mode)
    {
        if (!$enumString || trim($enumString) === "") {
            return null;
        }
        $parsed = \parseEnum($enumString);
        if (empty($parsed)) {
            return null;
        }
        if (
            $mode === "keep_if_valid" &&
            $current !== "" &&
            array_key_exists($current, $parsed)
        ) {
            return $current;
        }
        $codes = array_keys($parsed);
        switch ($mode) {
            case "first":
                return (string) $codes[0];
            case "min":
                return (string) min(array_map("strval", $codes));
            case "max":
                return (string) max(array_map("strval", $codes));
            case "none":
                return null;
            default:
                return (string) $codes[0];
        }
    }
}