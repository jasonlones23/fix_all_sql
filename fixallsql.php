
<?php
namespace FixAllSql;

use ExternalModules\AbstractExternalModule;

class FixAllSql extends AbstractExternalModule
{
    /** Defaults aligned with Rule H’s intent */
    const DEFAULT_BATCH_SIZE = 100; // overridden by dynamic sizing
    const DEFAULT_SELECTION_MODE = 'keep_if_valid'; // first|min|max|none

    /** AJAX entry points from config.json */
    function discover($project_id) {
        $this->guard($project_id);

        $scope = $this->scope($project_id);
        $sqlFields = $this->sqlFields($project_id, $scope);
        $batchInfo = $this->deriveBatching($project_id, count($sqlFields));

        $result = $this->discoverDiscrepancies($project_id, $sqlFields, $scope, $batchInfo);
        $this->log("Dry-run: {$result['count']} discrepancies found");
        return $result;
    }

    function fix($project_id) {
        $this->guard($project_id);

        if ($this->getProjectSetting('simulate_only')) {
            throw new \Exception("Project setting 'simulate_only' is ON. Turn it off to write fixes.");
        }

        $scope     = $this->scope($project_id);
        $sqlFields = $this->sqlFields($project_id, $scope);
        $batchInfo = $this->deriveBatching($project_id, count($sqlFields));

        $discrepancies = $this->discoverList($project_id, $sqlFields, $scope, $batchInfo);
        $selectionMode = $this->getProjectSetting('selection_mode') ?: self::DEFAULT_SELECTION_MODE;

        $maxBatch = (int)($this->getProjectSetting('batch_size') ?: $batchInfo['batch_size']);
        $fixed = 0; $errors = [];

        // Locking checks like Rule H
        $Locking = new \Locking();
        $Proj = $this->project();
        $records = $discrepancies['records'];
        $Locking->findLocked($Proj, $records);
        $Locking->findLockedWholeRecord(PROJECT_ID, $records);

        foreach ($discrepancies['items'] as $d) {
            if ($fixed >= $maxBatch) break;

            // Skip locked record-event-field
            $arm_id = $Proj->eventInfo[$d['event_id']]['arm_id'] ?? null;
            $lock_instance = ($d['instance'] == '' ? 1 : $d['instance']);
            $isLockedWhole = isset($Locking->lockedWhole[$d['record']][$arm_id]);
            $isLockedField = isset($Locking->locked[$d['record']][$d['event_id']][$lock_instance][$d['field']]);
            if ($isLockedWhole || $isLockedField) {
                $errors[] = ["record"=>$d['record'], "field"=>$d['field'], "error"=>"Locked; skipped"];
                continue;
            }

            // Determine expected value (re-evaluate enum now)
            $enum = $this->sqlEnumForContext($Proj, $d['field'], $d['raw_sql'], $d['record'], $d['event_id'], $d['instance']);
            $expected = $this->pickValue($enum, $d['current'], $selectionMode);
            if ($expected === null) {
                $errors[] = ["record"=>$d['record'], "field"=>$d['field'], "error"=>"No deterministic expected value"];
                continue;
            }
            if ($expected === $d['current']) { // no change needed
                continue;
            }

            // Save
            $payload = [
                "record_id" => $d['record'],
                $d['field'] => $expected,
                "redcap_event_name" => $Proj->getUniqueEventName($d['event_id'])
            ];
            $result = \REDCap::saveData($project_id, 'json', json_encode([$payload]), 'overwrite');
            if (!empty($result['errors'])) {
                $errors[] = ["record"=>$d['record'], "field"=>$d['field'], "error"=>implode("; ", $result['errors'])];
            } else {
                $fixed++;
                $this->log("Fixed SQL: {$d['record']} [{$payload['redcap_event_name']}] {$d['field']} => {$expected}");
            }
        }

        return [
            "fixed"     => $fixed,
            "errors"    => $errors,
            "remaining" => max(0, $discrepancies['count'] - $fixed)
        ];
    }

    /** --- Helpers -------------------------------------------------------- */

    private function guard($project_id) {
        // Rights
        $rights = \REDCap::getUserRights(USERID);
        if (empty($rights[USERID]) || !$rights[USERID]['design']) {
            throw new \Exception("Insufficient rights: design/admin required.");
        }
        // System toggle
        if (!$this->getSystemSetting('enable_module')) {
            throw new \Exception("Module disabled by system setting.");
        }
    }

    private function scope($project_id) {
        $events = array_filter(array_map('trim', explode(',', (string)$this->getProjectSetting('scope_events'))));
        $instruments = array_filter(array_map('trim', explode(',', (string)$this->getProjectSetting('scope_instruments'))));
        return ["events"=>$events, "instruments"=>$instruments];
    }

    private function project() {
        global $Proj; // REDCap core populates $Proj
        return $Proj;
    }

    /** Enumerate SQL fields in the dictionary (respect instrument scope) */
    private function sqlFields($project_id, $scope) {
        $ddCsv = \REDCap::getDataDictionary($project_id, 'csv');
        $list = [];
        $fp = fopen('php://temp', 'r+'); fwrite($fp, $ddCsv); rewind($fp);
        $header = fgetcsv($fp);
        while(($row = fgetcsv($fp)) !== false) {
            $rec = array_combine($header, $row);
            if (strtolower($rec['field_type']) === 'sql') {
                if (!empty($scope['instruments']) && !in_array($rec['form_name'], $scope['instruments'])) continue;
                $list[] = [
                    "field" => $rec['field_name'],
                    "form"  => $rec['form_name'],
                    "raw_sql" => $rec['select_choices_or_calculations'] // SQL lives here
                ];
            }
        }
        fclose($fp);
        return $list;
    }

    /** Derive Rule H-like batch sizing based on SQL field count */
    private function deriveBatching($project_id, $numSqlFields) {
        if ($numSqlFields > 300)      $batchSize = 5;
        elseif ($numSqlFields > 30)   $batchSize = 20;
        else                          $batchSize = 100;

        $recordCount = \Records::getRecordCount(PROJECT_ID);
        $maxThreshold = (int)$this->getSystemSetting('max_records_threshold');
        if ($maxThreshold && $recordCount > $maxThreshold) {
            throw new \Exception("Safety cut-off: {$recordCount} records exceeds system threshold {$maxThreshold}");
        }
        // Build batches like Rule H
        if ($recordCount > $batchSize) {
            $records = \Records::getRecordList(PROJECT_ID, null, true); // respect DAG via UI settings if desired
            $recordBatches = array_chunk($records, $batchSize);
        } else {
            $recordBatches = [ [] ]; // indicates "use ALL records" (parallels Rule H)
        }

        return [
            "batch_size"    => $batchSize,
            "record_batches"=> $recordBatches
        ];
    }

    /** Build discrepancy list with counts, sample, and raw items */
    private function discoverDiscrepancies($project_id, $sqlFields, $scope, $batchInfo) {
        $items = $this->discoverList($project_id, $sqlFields, $scope, $batchInfo);
        return [
            "count"   => $items['count'],
            "sample"  => array_slice($items['items'], 0, 25),
            "records" => $items['records']
        ];
    }

    /** Core discovery that mirrors Rule H/G mechanics */
    private function discoverList($project_id, $sqlFields, $scope, $batchInfo) {
        $Proj = $this->project();
        $items = []; $allRecords = [];
        $fieldsNoAccess = $this->checkFormLevelRights(array_column($sqlFields, 'field'));

        foreach ($batchInfo['record_batches'] as $batch) {
            // Pull data for the SQL fields across this batch (use Records::getData to normalize repeats/events)
            $fieldNames = array_column($sqlFields, 'field');
            $data = \Records::getData('array', $batch, $fieldNames, [], null,
                                      false, false, false, '', false, false, false, false, false, [], false, false, false, false, false, false,
                                      'EVENT', false, false, false, true);

            // Prepare locking context for UI notes (done in fix step for writes)
            foreach ($data as $record => $eventData) {
                $allRecords[] = $record;

                // Normalize longitudinal + repeat structure like Rule G
                foreach (array_keys($eventData) as $event_id0) {
                    $eventNormalized = ($event_id0 === 'repeat_instances')
                                       ? $eventData['repeat_instances']
                                       : [ $event_id0 => [ "" => [0 => $eventData[$event_id0] ] ] ];
                    foreach ($eventNormalized as $event_id => $data1) {
                        foreach ($data1 as $repeat_instrument => $data2) {
                            foreach ($data2 as $instance => $row) {
                                foreach ($sqlFields as $sf) {
                                    $field = $sf['field'];
                                    if (!array_key_exists($field, $row)) continue;

                                    // Re-evaluate enum for SmartVar SQL per Rule G
                                    $enum = $this->sqlEnumForContext($Proj, $field, $sf['raw_sql'], $record, $event_id, $instance);
                                    $current = is_array($row[$field]) ? $row[$field] : (string)$row[$field];

                                    // If current is blank/missing code, skip unless enum yields a deterministic single value
                                    $expected = $this->pickValue($enum, $current, $this->getProjectSetting('selection_mode') ?: self::DEFAULT_SELECTION_MODE);
                                    if ($expected === null) continue;

                                    // Discrepancy if current != expected
                                    if ($current !== $expected) {
                                        $items[] = [
                                            "record"   => $record,
                                            "event_id" => $event_id,
                                            "instance" => $instance,
                                            "field"    => $field,
                                            "current"  => $current,
                                            "expected" => $expected,
                                            "raw_sql"  => $sf['raw_sql'],
                                            "form"     => $sf['form'],
                                            "no_access"=> in_array($field, $fieldsNoAccess)
                                        ];
                                    }
                                }
                            }
                        }
                    }
                }
            }
            // free batch
            unset($data);
        }

        return [
            "count"   => count($items),
            "items"   => $items,
            "records" => array_values(array_unique($allRecords))
        ];
    }

    /** Form-level rights (similar intent to Rule H/G) */
    private function checkFormLevelRights($fields) {
        // In real code, map fields -> forms and compare to user rights; here we return [] (no restriction)
        // You can fill this with your local helper to prevent showing values for forms the user cannot access
        return [];
    }

    /** Convert SQL to enum for a given record/event/instance, per Rule G pattern */
    private function sqlEnumForContext($Proj, $field, $rawSql, $record, $event_id, $instance) {
        // Smart Variable SQL needs per-row re-evaluation
        if (\Piping::containsSpecialTags($rawSql)) {
            // getSqlFieldEnum(sql, pid, record, event_id, instance, ..., form_name)
            return \getSqlFieldEnum($rawSql, $Proj->project_id, $record, $event_id, $instance, null, null, $Proj->metadata[$field]['form_name']);
        }
        // Plain SQL: get once and parse
        return \getSqlFieldEnum($rawSql);
    }

    /** Pick a deterministic value from enum options based on selection mode */
    private function pickValue($enumString, $current, $mode) {
        if (!$enumString || trim($enumString) === '') return null;
        $parsed = \parseEnum($enumString); // returns [code => label, ...]
        if (empty($parsed)) return null;

        // keep-if-valid: if current is still in enum, keep it
        if ($mode === 'keep_if_valid' && $current !== '' && array_key_exists($current, $parsed)) {
            return $current;
        }
        // otherwise choose deterministically
        $codes = array_keys($parsed);
        switch ($mode) {
            case 'first': return (string)$codes[0];
            case 'min':   $min = min(array_map('strval', $codes)); return $min;
            case 'max':   $max = max(array_map('strval', $codes)); return $max;
            case 'none':  return null;
            default:      return (string)$            default:      return (string)$codes[0]; // default to first
        }
    }
