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
        $sqlFields = $this->sqlFields($project_id, $scope);
        if (empty($sqlFields)) {
            return ["count" => 0, "sample" => [], "records" => []];
        }

        $batchInfo = $this->deriveBatching($project_id, count($sqlFields));
        $result = $this->discoverList($project_id, $sqlFields, $scope, $batchInfo);

        return [
            "count"   => $result["count"],
            "sample"  => array_slice($result["items"], 0, 25),
            "records" => $result["records"],
        ];
    }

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
        $events = array_filter(array_map("trim", explode(",", (string)$this->getProjectSetting("scope_events"))));
        $instruments = array_filter(array_map("trim", explode(",", (string)$this->getProjectSetting("scope_instruments"))));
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
            if (!empty($scope['instruments']) && !in_array($meta['form_name'], $scope['instruments'])) continue;
            $raw = trim((string)($meta['element_enum'] ?? ''));
            if ($raw === '' || stripos($raw, 'select') !== 0) continue;
            $fields[] = ['field' => $field, 'form' => $meta['form_name'], 'raw_sql' => $raw];
        }
        return $fields;
    }

    private function deriveBatching($project_id, $numSqlFields)
    {
        if ($numSqlFields > 300) $batchSize = 5;
        elseif ($numSqlFields > 30) $batchSize = 20;
        else $batchSize = 100;

        $recordCount = \Records::getRecordCount(PROJECT_ID);
        $maxThreshold = (int)$this->getSystemSetting("max_records_threshold");
        if ($maxThreshold && $recordCount > $maxThreshold) {
            throw new \Exception("Safety cut-off: {$recordCount} > {$maxThreshold}");
        }

        if ($recordCount > $batchSize) {
            $records = \Records::getRecordList(PROJECT_ID, null, true);
            $recordBatches = array_chunk($records, $batchSize);
        } else {
            $recordBatches = [[]];
        }

        return ["batch_size" => $batchSize, "record_batches" => $recordBatches];
    }

    private function buildRecordLink($pid, $record, $form, $field, $event_id = null, $instance = 1)
    {
        $url = APP_PATH_WEBROOT . "DataEntry/index.php";
        $params = [
            'pid'      => $pid,
            'id'       => $record,
            'page'     => $form,
            'fldfocus' => $field
        ];
        if ($event_id) $params['event_id'] = $event_id;
        if ($instance && $instance > 1) $params['instance'] = $instance;

        return $url . '?' . http_build_query($params);
    }

    /** --- FIX --- */
    public function fix($project_id)
    {
        $this->guard($project_id);

        $scope      = $this->scope($project_id);
        $sqlFields  = $this->sqlFields($project_id, $scope);
        $batchInfo  = $this->deriveBatching($project_id, count($sqlFields));
        $discovered = $this->discoverList($project_id, $sqlFields, $scope, $batchInfo);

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
            $lockedField = isset($Locking->locked[$record][$event_id][$instance][$field]);

            if ($lockedWhole || $lockedField) {
                $report['locked']++;
                $report['details'][] = [
                    'record' => $record,
                    'field'  => $field,
                    'status' => 'locked'
                ];
                continue;
            }

            // Evaluate SQL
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
                $report['details'][] = [
                    'record' => $record,
                    'field'  => $field,
                    'status' => 'unchanged'
                ];
                continue;
            }

            $parsed   = \parseEnum($enum);
            $expected = (string) array_key_first($parsed);

            // Get current stored value
            $storedData = \REDCap::getData($project_id, 'array', $record, $field, $event_id, $instance);
            $current = $storedData[$record][$event_id][$instance][$field] ?? $storedData[$record][$event_id][$field] ?? '';
            $current = (string)$current;

            // Skip if no change
            if ($expected === $current) {
                $report['unchanged']++;
                $report['details'][] = [
                    'record' => $record,
                    'field'  => $field,
                    'status' => 'unchanged'
                ];
                continue;
            }

            // ---- DIRECT DATABASE WRITE ----
            $sql = "
                INSERT INTO redcap_data (project_id, event_id, record, field_name, value, instance, timestamp)
                VALUES (?, ?, ?, ?, ?, ?, NOW())
                ON DUPLICATE KEY UPDATE value = VALUES(value), timestamp = NOW()
            ";
            $params = [$project_id, $event_id, $record, $field, $expected, $instance];

            $res = db_query($sql, $params);

            if ($res) {
                $report['fixed']++;
                $report['details'][] = [
                    'record'   => $record,
                    'field'    => $field,
                    'from'     => $current,
                    'to'       => $expected,
                    'status'   => 'fixed',
                    'link'     => $this->buildRecordLink($project_id, $record, $d['form'], $field, $event_id, $instance)
                ];
            } else {
                $report['errors']++;
                $report['details'][] = [
                    'record'  => $record,
                    'field'   => $field,
                    'status'  => 'error',
                    'error'   => 'Database write failed',
                    'link'    => $this->buildRecordLink($project_id, $record, $d['form'], $field, $event_id, $instance)
                ];
            }
        }

        return $report;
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

    private function discoverList($project_id, $sqlFields, $scope, $batchInfo)
    {
        $Proj = $this->project();
        $items = [];
        $recordsSeen = [];
        $records = \Records::getRecordList($project_id);

        foreach (array_keys($records) as $record) {
            $recordsSeen[] = $record;
            $eventsToCheck = $Proj->longitudinal ? array_keys($Proj->eventInfo) : [array_key_first($Proj->eventInfo)];

            foreach ($eventsToCheck as $event_id) {
                foreach ($sqlFields as $sf) {
                    $field = $sf['field'];
                    $enum = $this->sqlEnumForContext($Proj, $field, $sf['raw_sql'], $record, $event_id, 1);
                    if (!$enum) continue;

                    $parsed = \parseEnum($enum);
                    if (count($parsed) !== 1) continue;

                    $expected = (string)array_key_first($parsed);
                    $storedData = \REDCap::getData($project_id, 'array', $record, $field, $event_id);
                    $stored = $storedData[$record][$event_id][1][$field] ?? $storedData[$record][$event_id][$field] ?? '';
                    $stored = (string)$stored;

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