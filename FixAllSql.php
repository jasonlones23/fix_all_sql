<?php
namespace OSU\FixAllSql;

use ExternalModules\AbstractExternalModule;

class FixAllSql extends AbstractExternalModule
{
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

        $result = $this->discoverList($project_id, $sqlFields, $scope, $batchInfo);

        $this->log("Discrepancies found: " . count($result["items"]));
        if (!empty($result["items"])) {
            foreach (array_slice($result["items"], 0, 10) as $d) {
                $this->log("Discrepancy sample: " . print_r($d, true));
            }
        }

        $this->log("=== Fix All SQL: Discover End ===");

        return [
            "count"   => $result["count"],
            "sample"  => array_slice($result["items"], 0, 25),
            "records" => $result["records"],
        ];
    }

    /** --- Fix discovered SQL discrepancies --- */
    public function fix($project_id)
    {
        $this->guard($project_id);

        if ($this->getProjectSetting("simulate_only")) {
            throw new \Exception("simulate_only is enabled—disable to perform writes.");
        }

        $scope = $this->scope($project_id);
        $sqlFields = $this->sqlFields($project_id, $scope);
        $batchInfo = $this->deriveBatching($project_id, count($sqlFields));

        // Discover first
        $discovered = $this->discoverList($project_id, $sqlFields, $scope, $batchInfo);

        $selection = $this->getProjectSetting("selection_mode")
            ?: self::DEFAULT_SELECTION_MODE;

        $maxBatch = (int) (
            $this->getProjectSetting("batch_size")
            ?: $batchInfo["batch_size"]
        );

        $Proj = $this->project();

        $report = [
            'attempted' => 0,
            'fixed'     => 0,
            'unchanged' => 0,
            'locked'    => 0,
            'errors'    => 0,
            'details'   => []
        ];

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

            if ($lockedWhole || $lockedField) {
                $report['locked']++;
                $report['details'][] = [
                    'record' => $record,
                    'field'  => $field,
                    'status' => 'locked'
                ];
                continue;
            }

            // Re-evaluate SQL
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

            // Determine expected value
            $expected = $this->pickValue($enum, $d['current'], $selection);

            if ($expected === null || (string)$expected === (string)$d['current']) {
                $report['unchanged']++;
                $report['details'][] = [
                    'record' => $record,
                    'field'  => $field,
                    'status' => 'unchanged'
                ];
                continue;
            }

            // Save value safely
            $payload = [
                'record_id'        => $record,
                $field             => $expected,
                'redcap_event_name'=> $Proj->eventInfo[$event_id]['event_name']
            ];

            $result = \REDCap::saveData($project_id, 'json', json_encode([$payload]), 'overwrite');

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
                    'from'     => $d['current'],   // ✅ now correctly populated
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
        $events = array_filter(array_map("trim", explode(",", (string) $this->getProjectSetting("scope_events"))));
        $instruments = array_filter(array_map("trim", explode(",", (string) $this->getProjectSetting("scope_instruments"))));
        return ["events" => $events, "instruments" => $instruments];
    }

    private function project()
    {
        global $Proj;
        return $Proj;
    }

    private function sqlFields($project_id, $scope)
    {
        $Proj = $this->project();
        $fields = [];

        foreach ($Proj->metadata as $field => $meta) {

            if (!empty($scope['instruments']) && !in_array($meta['form_name'], $scope['instruments'])) {
                continue;
            }

            $raw = trim((string)($meta['element_enum'] ?? ''));
            if ($raw === '') continue;
            if (stripos($raw, 'select') !== 0) continue;

            $fields[] = [
                'field'   => $field,
                'form'    => $meta['form_name'],
                'raw_sql' => $raw
            ];
        }
        return $fields;
    }

    private function deriveBatching($project_id, $numSqlFields)
    {
        if ($numSqlFields > 300) $batchSize = 5;
        elseif ($numSqlFields > 30) $batchSize = 20;
        else $batchSize = 100;

        $recordCount = \Records::getRecordCount(PROJECT_ID);
        $maxThreshold = (int) $this->getSystemSetting("max_records_threshold");
        if ($maxThreshold && $recordCount > $maxThreshold) {
            throw new \Exception("Safety cut-off: {$recordCount} > {$maxThreshold}");
        }

        if ($recordCount > $batchSize) {
            $records = \Records::getRecordList(PROJECT_ID, null, true);
            $recordBatches = array_chunk($records, $batchSize);
        } else {
            $recordBatches = [ [] ];
        }

        return ["batch_size" => $batchSize, "record_batches" => $recordBatches];
    }

    /** Get stored value safely */
    private function getStoredValue($record, $field, $event_id = null, $instance = 1)
    {
        global $Proj;

        $instance = (int)($instance ?: 1);

        // Use default event_id for non-longitudinal projects
        if (!$Proj->longitudinal) {
            $event_id = array_key_first($Proj->eventInfo);
        }
        $event_id = (int)$event_id;

        $sql = "
            SELECT value
            FROM redcap_data
            WHERE project_id = ?
            AND record = ?
            AND field_name = ?
            AND event_id = ?
            AND instance = ?
            LIMIT 1
        ";

        $q = db_query($sql, [
            $Proj->project_id,
            $record,
            $field,
            $event_id,
            $instance
        ]);

        if (!$q || db_num_rows($q) === 0) {
            return null;
        }

        return db_result($q, 0, 'value');
    }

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

    private function pickValue($enum, $current, $mode)
    {
        if (!$enum) return null;

        $parsed = parseEnum($enum);
        if (count($parsed) !== 1) return null;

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

    /** --- Discover SQL discrepancies --- */
    private function discoverList($project_id, $sqlFields, $scope, $batchInfo)
    {
        $Proj = $this->project();
        $items = [];
        $recordsSeen = [];

        // Get all records for this project
        $records = \Records::getRecordList($project_id);

        foreach ($records as $record) {
            $recordsSeen[] = $record;

            // Determine events to check for this record
            $eventsToCheck = [];

            if ($Proj->longitudinal) {
                // Longitudinal: check all events or scoped events
                foreach ($Proj->eventInfo as $event_id => $eventMeta) {
                    if (!empty($scope['events'])) {
                        $uen = $eventMeta['name'];
                        if (!in_array($uen, $scope['events'])) continue;
                    }
                    $eventsToCheck[] = $event_id;
                }
            } else {
                // Non-longitudinal: just use first event
                $eventsToCheck[] = $Proj->firstEventId();
            }

            foreach ($eventsToCheck as $event_id) {
                foreach ($sqlFields as $sf) {
                    $field = $sf['field'];

                    // Skip field-event mismatch
                    if (!empty($Proj->metadata[$field]['event_id']) &&
                        $Proj->metadata[$field]['event_id'] != $event_id) {
                        continue;
                    }

                    // Skip repeating instruments
                    if (!empty($Proj->metadata[$field]['repeat_instrument'])) {
                        $this->log("Skipping repeating field {$field}");
                        continue;
                    }

                    // Evaluate SQL
                    $enum = $this->sqlEnumForContext(
                        $Proj,
                        $field,
                        $sf['raw_sql'],
                        $record,
                        $event_id,
                        1 // instance
                    );

                    if (!$enum) {
                        $this->log("SQL ENUM empty for {$field}, record {$record}, event {$event_id}");
                        continue;
                    }

                    $parsed = \parseEnum($enum);
                    if (count($parsed) !== 1) {
                        $this->log("Skipping {$field}: SQL returned " . count($parsed) . " results");
                        continue;
                    }

                    $expected = (string) array_key_first($parsed);

                    // Get stored value using correct event_id/instance
                    $stored = $this->getStoredValue(
                        $record,
                        $field,
                        $event_id,
                        1
                    );

                    // Normalize
                    $stored = ($stored === null) ? '' : (string)$stored;

                    // 🔍 Debug: log stored vs expected
                    $this->log("COMPARE record={$record} field={$field} event_id={$event_id}");
                    $this->log("  STORED   = " . var_export($stored, true));
                    $this->log("  EXPECTED = " . var_export($expected, true));

                    // Only store discrepancies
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