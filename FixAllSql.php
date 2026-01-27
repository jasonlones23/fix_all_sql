<?php
namespace OSU\FixAllSql;

use ExternalModules\AbstractExternalModule;

class FixAllSql extends AbstractExternalModule
{
    const DEFAULT_SELECTION_MODE = "always_replace";

    /** -----------------------
     * DISCOVER
     * ----------------------- */
    public function discover($project_id)
    {
        $this->guard($project_id);

        $scope = $this->scope($project_id);
        $sqlFields = $this->sqlFields($project_id, $scope);

        if (empty($sqlFields)) {
            return ["count" => 0, "sample" => [], "records" => []];
        }

        $records = \Records::getRecordList($project_id);
        $Proj = $this->project();

        $items = [];
        $recordsSeen = [];

        foreach (array_keys($records) as $record) {
            $recordsSeen[] = $record;

            $eventsToCheck = $Proj->longitudinal ? array_keys($Proj->eventInfo) : [array_key_first($Proj->eventInfo)];

            foreach ($eventsToCheck as $event_id) {
                foreach ($sqlFields as $sf) {
                    $field = $sf['field'];
                    $form  = $sf['form'];

                    // Event scoping
                    if (!empty($Proj->metadata[$field]['event_id']) && $Proj->metadata[$field]['event_id'] != $event_id) {
                        continue;
                    }

                    $expected = $this->evaluateSql($sf['raw_sql'], $project_id, $record, $event_id);

                    // Skip if SQL returned null
                    if ($expected === null) continue;

                    // Get stored value
                    $storedData = \REDCap::getData($project_id, 'array', $record, $field, $event_id);
                    $instance = !empty($Proj->metadata[$field]['repeat_instrument']) ? 1 : null;

                    if ($instance) {
                        $stored = $storedData[$record][$event_id][$instance][$field] ?? '';
                    } else {
                        $stored = $storedData[$record][$event_id][$field] ?? '';
                    }

                    if ((string)$stored !== (string)$expected) {
                        $items[] = [
                            'record'   => $record,
                            'event_id' => $event_id,
                            'instance' => $instance ?: 1,
                            'field'    => $field,
                            'current'  => $stored,
                            'expected' => $expected,
                            'form'     => $form,
                            'raw_sql'  => $sf['raw_sql'],
                            'reason'   => $stored === '' ? 'empty' : 'mismatch'
                        ];
                    }
                }
            }
        }

        return [
            'count'   => count($items),
            'sample'  => array_slice($items, 0, 25),
            'records' => array_values(array_unique($recordsSeen))
        ];
    }

    /** -----------------------
     * FIX
     * ----------------------- */
    public function fix($project_id)
    {
        $this->guard($project_id);

        if ($this->getProjectSetting("simulate_only")) {
            throw new \Exception("simulate_only is enabled—disable to perform writes.");
        }

        $scope      = $this->scope($project_id);
        $sqlFields  = $this->sqlFields($project_id, $scope);
        $discovered = $this->discover($project_id);
        $Proj       = $this->project();

        $report = [
            'attempted' => 0,
            'fixed'     => 0,
            'unchanged' => 0,
            'locked'    => 0,
            'errors'    => 0,
            'details'   => []
        ];

        // Check locks
        $Locking = new \Locking();
        $Locking->findLocked($Proj, $discovered['records']);
        $Locking->findLockedWholeRecord($project_id, $discovered['records']);

        foreach ($discovered['items'] as $d) {
            $report['attempted']++;
            $record   = $d['record'];
            $field    = $d['field'];
            $event_id = $d['event_id'];
            $instance = $d['instance'] ?? 1;
            $form     = $d['form'];
            $expected = $d['expected'];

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

            // Prepare payload for saveData
            $payload = [
                'record_id' => $record,
                $field      => $expected,
                'redcap_event_name' => $Proj->eventInfo[$event_id]['event_name']
            ];

            if ($instance > 1) {
                $payload['redcap_repeat_instrument'] = $Proj->metadata[$field]['repeat_instrument'] ?? null;
                $payload['redcap_repeat_instance']   = $instance;
            }

            $result = \REDCap::saveData($project_id, 'json', json_encode([$payload]), 'overwrite');

            if (!empty($result['errors'])) {
                $report['errors']++;
                $report['details'][] = [
                    'record' => $record,
                    'field'  => $field,
                    'status' => 'error',
                    'error'  => implode('; ', $result['errors']),
                    'link'   => $this->buildRecordLink($project_id, $record, $form, $field, $event_id, $instance)
                ];
            } else {
                $report['fixed']++;
                $report['details'][] = [
                    'record' => $record,
                    'field'  => $field,
                    'from'   => $d['current'],
                    'to'     => $expected,
                    'status' => 'fixed',
                    'link'   => $this->buildRecordLink($project_id, $record, $form, $field, $event_id, $instance)
                ];
            }
        }

        return $report;
    }

    /** -----------------------
     * HELPERS
     * ----------------------- */
    private function guard($project_id)
    {
        $rights = \REDCap::getUserRights(USERID);
        if (empty($rights[USERID]) || !$rights[USERID]['design']) {
            throw new \Exception("Insufficient rights: design/admin required.");
        }
        if (!$this->getSystemSetting('enable_module')) {
            throw new \Exception("Module disabled by system setting.");
        }
    }

    private function project()
    {
        global $Proj;
        return $Proj;
    }

    private function scope($project_id)
    {
        $events = array_filter(array_map('trim', explode(',', (string)$this->getProjectSetting('scope_events'))));
        $instruments = array_filter(array_map('trim', explode(',', (string)$this->getProjectSetting('scope_instruments'))));
        return ['events' => $events, 'instruments' => $instruments];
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
        if ($instance > 1) $params['instance'] = $instance;
        return $url . '?' . http_build_query($params);
    }

    private function evaluateSql($sql, $project_id, $record, $event_id, $instance = 1)
    {
        // Use REDCap piping context
        global $Proj;

        if (\Piping::containsSpecialTags($sql)) {
            $enum = \getSqlFieldEnum($sql, $Proj->project_id, $record, $event_id, $instance, null, null, $Proj->metadata[$field]['form_name']);
        } else {
            $enum = \getSqlFieldEnum($sql);
        }

        if (!$enum) return null;

        $parsed = \parseEnum($enum);
        if (count($parsed) !== 1) return null;

        return (string)array_key_first($parsed);
    }
}