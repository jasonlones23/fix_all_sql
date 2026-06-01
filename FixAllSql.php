<?php
namespace OSU\FixAllSql;

use ExternalModules\AbstractExternalModule;

class FixAllSql extends AbstractExternalModule
{
    const DEFAULT_SELECTION_MODE = 'keep_if_valid';
    const DEFAULT_RECORD_LIMIT = 0;      // 0 = all
    const MAX_RECORD_LIMIT = 100000;     // sanity cap

    /** @var array */
    private $repeatConfigCache = [];

    /** @var array */
    private $formFieldsCache = [];

    /**
     * Dry-run discovery only.
     */
    public function discover($project_id, array $overrides = [])
    {
        $this->guard($project_id);

        $Proj = $this->project();
        $options = $this->getRunOptions($project_id, $overrides);

        $this->log("=== Fix All SQL: Discover Start ===");
        $this->log("Effective options: " . print_r($options, true));

        $sqlFields = $this->sqlFields($project_id, $options);
        $this->log("SQL fields found: " . count($sqlFields));

        if (empty($sqlFields)) {
            $this->log("No SQL fields found for this project/scope.");
            $this->log("=== Fix All SQL: Discover End ===");
            return [
                'count'           => 0,
                'sample'          => [],
                'records'         => [],
                'items'           => [],
                'records_scanned' => 0,
            ];
        }

        $records = $this->getTargetRecords($project_id, $options);
        $this->log("Target record count: " . count($records));

        $result = $this->discoverList($project_id, $Proj, $sqlFields, $options, $records);

        $this->log("Discrepancies found: " . $result['count']);
        if (!empty($result['items'])) {
            foreach (array_slice($result['items'], 0, 10) as $sample) {
                $this->log("Discrepancy sample: " . print_r($sample, true));
            }
        }

        $this->log("=== Fix All SQL: Discover End ===");

        return [
            'count'           => $result['count'],
            'sample'          => array_slice($result['items'], 0, 25),
            'records'         => $result['records'],
            'items'           => $result['items'],
            'records_scanned' => count($records),
        ];
    }

    /**
     * Live fix.
     */
    public function fix($project_id, array $overrides = [])
    {
        $this->guard($project_id);

        $Proj = $this->project();
        $options = $this->getRunOptions($project_id, $overrides);

        if (!empty($options['simulate_only'])) {
            throw new \Exception("simulate_only is enabled/effective—disable it to perform writes.");
        }

        $this->log("=== Fix All SQL: Fix Start ===");
        $this->log("Effective options: " . print_r($options, true));

        $sqlFields = $this->sqlFields($project_id, $options);
        $this->log("SQL fields found: " . count($sqlFields));

        if (empty($sqlFields)) {
            $this->log("No SQL fields found for this project/scope.");
            $this->log("=== Fix All SQL: Fix End ===");
            return [
                'records_scanned' => 0,
                'attempted'       => 0,
                'fixed'           => 0,
                'unchanged'       => 0,
                'locked'          => 0,
                'manual'          => 0,
                'errors'          => 0,
                'details'         => [],
            ];
        }

        $records = $this->getTargetRecords($project_id, $options);
        $this->log("Target record count: " . count($records));

        $discovered = $this->discoverList($project_id, $Proj, $sqlFields, $options, $records);

        $report = [
            'records_scanned' => count($records),
            'attempted'       => 0,
            'fixed'           => 0,
            'unchanged'       => 0,
            'locked'          => 0,
            'manual'          => 0,
            'errors'          => 0,
            'details'         => [],
        ];

        if (empty($discovered['items'])) {
            $this->log("Nothing to fix.");
            $this->log("=== Fix All SQL: Fix End ===");
            return $report;
        }

        $Locking = new \Locking();
        $Locking->findLocked($Proj, $discovered['records']);
        $Locking->findLockedWholeRecord($project_id, $discovered['records']);

        foreach ($discovered['items'] as $item) {
            // Only process rows that discovery explicitly marked as fixable
            if (($item['status'] ?? '') !== 'fixable') {
                $report['unchanged']++;
                $report['details'][] = [
                    'record'            => $item['record'] ?? '',
                    'event_id'          => $item['event_id'] ?? '',
                    'instance'          => $item['instance'] ?? 1,
                    'repeat_instrument' => $item['repeat_instrument'] ?? '',
                    'field'             => $item['field'] ?? '',
                    'status'            => 'unchanged',
                    'reason'            => 'skipped non-fixable discovery item',
                ];
                continue;
            }

            $report['attempted']++;

            $record           = $item['record'];
            $field            = $item['field'];
            $form             = $item['form'];
            $event_id         = (int)$item['event_id'];
            $instance         = (int)$item['instance'];
            $repeatInstrument = (string)$item['repeat_instrument'];
            $expected         = (string)$item['expected'];

            $arm_id = $Proj->eventInfo[$event_id]['arm_id'] ?? null;

            $lockedWhole = ($arm_id !== null && isset($Locking->lockedWhole[$record][$arm_id]));
            $lockedField = isset($Locking->locked[$record][$event_id][$instance][$field]);

            if ($lockedWhole || $lockedField) {
                $report['locked']++;
                $report['details'][] = [
                    'record'            => $record,
                    'event_id'          => $event_id,
                    'instance'          => $instance,
                    'repeat_instrument' => $repeatInstrument,
                    'field'             => $field,
                    'status'            => 'locked',
                    'link'              => $this->buildRecordLink($project_id, $record, $form, $field, $event_id, $instance),
                ];
                continue;
            }

            $current = $this->getCurrentValue($project_id, $record, $field, $event_id, $instance);
            $current = ($current === null) ? '' : (string)$current;

            if ($current === $expected) {
                $report['unchanged']++;
                $report['details'][] = [
                    'record'            => $record,
                    'event_id'          => $event_id,
                    'instance'          => $instance,
                    'repeat_instrument' => $repeatInstrument,
                    'field'             => $field,
                    'status'            => 'unchanged',
                ];
                continue;
            }

            $payloadRow = $this->buildSavePayloadRow(
                $Proj,
                $record,
                $field,
                $expected,
                $event_id,
                $repeatInstrument,
                $instance
            );

            $result = \REDCap::saveData(
                $project_id,
                'json',
                json_encode([$payloadRow]),
                'overwrite'
            );

            $this->log("DEBUG save payload: " . json_encode($payloadRow));
            $this->log("DEBUG save result: " . print_r($result, true));

            $afterSave = $this->getCurrentValue($project_id, $record, $field, $event_id, $instance);
            $this->log("DEBUG value immediately after save for record={$record}, field={$field}, event_id={$event_id}, instance={$instance}: " . var_export($afterSave, true));

            $classification = $this->classifySaveResult($result);

            if ($classification['status'] === 'ok') {
                $report['fixed']++;
                $report['details'][] = [
                    'record'            => $record,
                    'event_id'          => $event_id,
                    'instance'          => $instance,
                    'repeat_instrument' => $repeatInstrument,
                    'field'             => $field,
                    'from'              => $current,
                    'to'                => $expected,
                    'status'            => 'fixed',
                ];
            } elseif ($classification['status'] === 'manual') {
                $report['manual']++;
                $report['details'][] = [
                    'record'            => $record,
                    'event_id'          => $event_id,
                    'instance'          => $instance,
                    'repeat_instrument' => $repeatInstrument,
                    'field'             => $field,
                    'current'           => $current,
                    'expected'          => $expected,
                    'status'            => 'manual',
                    'reason'            => $classification['reason'],
                    'error'             => $classification['error'],
                    'link'              => $this->buildRecordLink($project_id, $record, $form, $field, $event_id, $instance),
                ];
            } else {
                $report['errors']++;
                $report['details'][] = [
                    'record'            => $record,
                    'event_id'          => $event_id,
                    'instance'          => $instance,
                    'repeat_instrument' => $repeatInstrument,
                    'field'             => $field,
                    'status'            => 'error',
                    'error'             => $classification['error'],
                    'link'              => $this->buildRecordLink($project_id, $record, $form, $field, $event_id, $instance),
                ];
            }
        }

        $this->log("Fix All SQL summary: " . print_r($report, true));
        $this->log("=== Fix All SQL: Fix End ===");

        return $report;
    }

    /** ---------------------------------------------------------------------
     *  Guard / options / project helpers
     *  ------------------------------------------------------------------ */

    private function guard($project_id)
    {
        $rights = \REDCap::getUserRights(USERID);

        if (empty($rights[USERID]) || empty($rights[USERID]['design'])) {
            throw new \Exception("Insufficient rights: design/admin required.");
        }

        if (!$this->getSystemSetting('enable_module')) {
            throw new \Exception("Module disabled by system setting.");
        }

        $recordCount = \Records::getRecordCount($project_id);
        $maxThreshold = (int)$this->getSystemSetting('max_records_threshold');

        if ($maxThreshold > 0 && $recordCount > $maxThreshold) {
            throw new \Exception("Safety cut-off: {$recordCount} > {$maxThreshold}");
        }
    }

    private function project()
    {
        global $Proj;
        return $Proj;
    }

    private function getRunOptions($project_id, array $overrides = [])
    {
        $Proj = $this->project();

        $configuredEvents = $overrides['scope_events'] ?? $this->getProjectSetting('scope_events');
        $configuredInstruments = $overrides['scope_instruments'] ?? $this->getProjectSetting('scope_instruments');
        $configuredRecordLimit = $overrides['record_limit'] ?? $this->getProjectSetting('record_limit');
        $configuredSimulate = $overrides['simulate_only'] ?? $this->getProjectSetting('simulate_only');
        $configuredSelection = $overrides['selection_mode'] ?? $this->getProjectSetting('selection_mode');

        $scopeEvents = $this->normalizeCsvList($configuredEvents);
        $scopeInstruments = $this->normalizeCsvList($configuredInstruments);

        $allowedSelectionModes = ['keep_if_valid', 'first', 'min', 'max', 'none'];
        $selectionMode = trim((string)$configuredSelection);
        if ($selectionMode === '' || !in_array($selectionMode, $allowedSelectionModes, true)) {
            $selectionMode = self::DEFAULT_SELECTION_MODE;
        }

        $recordLimit = (int)$configuredRecordLimit;
        if ($recordLimit < 0) {
            $recordLimit = self::DEFAULT_RECORD_LIMIT;
        }
        $recordLimit = min($recordLimit, self::MAX_RECORD_LIMIT);

        $resolvedEventIds = $this->resolveScopedEventIds($Proj, $scopeEvents);
        $validInstruments = $this->resolveScopedInstruments($Proj, $scopeInstruments);

        return [
            'scope_events'       => $scopeEvents,
            'scope_instruments'  => $validInstruments,
            'event_ids'          => $resolvedEventIds,
            'record_limit'       => $recordLimit,
            'simulate_only'      => !empty($configuredSimulate),
            'selection_mode'     => $selectionMode,
        ];
    }

    private function normalizeCsvList($value)
    {
        $parts = array_map('trim', explode(',', (string)$value));
        $parts = array_filter($parts, function ($v) {
            return $v !== '';
        });

        return array_values(array_unique($parts));
    }

    private function resolveScopedInstruments($Proj, array $scopeInstruments)
    {
        if (empty($scopeInstruments)) {
            return [];
        }

        $allForms = array_keys((array)$Proj->forms);
        return array_values(array_intersect($scopeInstruments, $allForms));
    }

    private function resolveScopedEventIds($Proj, array $scopeEvents)
    {
        if (!$Proj->longitudinal) {
            return [array_key_first((array)$Proj->eventInfo)];
        }

        if (empty($scopeEvents)) {
            return array_map('intval', array_keys((array)$Proj->eventInfo));
        }

        $matched = [];

        foreach ($Proj->eventInfo as $event_id => $eventMeta) {
            $candidates = [
                (string)($eventMeta['name'] ?? ''),
                (string)($eventMeta['unique_event_name'] ?? ''),
                (string)($eventMeta['event_name'] ?? ''),
                (string)($eventMeta['descrip'] ?? ''),
            ];

            foreach ($scopeEvents as $needle) {
                if (in_array($needle, $candidates, true)) {
                    $matched[] = (int)$event_id;
                    break;
                }
            }
        }

        return array_values(array_unique($matched));
    }

    private function getTargetRecords($project_id, array $options)
    {
        $records = \Records::getRecordList($project_id, null, true);
        $records = array_values($records);

        if (empty($records)) {
            return [];
        }

        $recordLimit = (int)($options['record_limit'] ?? 0);

        if ($recordLimit > 0) {
            $records = array_slice($records, 0, $recordLimit);
        }

        return $records;
    }

    /** ---------------------------------------------------------------------
     *  SQL field discovery / event applicability
     *  ------------------------------------------------------------------ */

    private function sqlFields($project_id, array $options)
    {
        $Proj = $this->project();
        $fields = [];

        foreach ($Proj->metadata as $field => $meta) {
            $form = (string)($meta['form_name'] ?? '');
            $type = strtolower(trim((string)($meta['element_type'] ?? '')));
            $rawSql = trim((string)($meta['element_enum'] ?? ''));

            if (!empty($options['scope_instruments']) && !in_array($form, $options['scope_instruments'], true)) {
                continue;
            }

            // Prefer explicit SQL field type when present.
            if ($type !== 'sql') {
                // Fallback for environments where type is inconsistent but enum is raw SQL.
                if ($rawSql === '' || stripos($rawSql, 'select') !== 0) {
                    continue;
                }
            } elseif ($rawSql === '') {
                continue;
            }

            $fields[] = [
                'field'   => $field,
                'form'    => $form,
                'raw_sql' => $rawSql,
            ];
        }

        return $fields;
    }

    private function formAppliesToEvent($Proj, $form, $event_id)
    {
        if (!$Proj->longitudinal) {
            return true;
        }

        if (!isset($Proj->eventsForms[$event_id]) || !is_array($Proj->eventsForms[$event_id])) {
            return false;
        }

        return in_array($form, $Proj->eventsForms[$event_id], true);
    }

    private function uniqueEventName($Proj, $event_id)
    {
        foreach (['name', 'unique_event_name', 'event_name'] as $key) {
            if (!empty($Proj->eventInfo[$event_id][$key])) {
                return $Proj->eventInfo[$event_id][$key];
            }
        }

        throw new \Exception("Unable to resolve unique event name for event_id {$event_id}");
    }

    /** ---------------------------------------------------------------------
     *  Repeat-awareness
     *  ------------------------------------------------------------------ */

    private function getRepeatConfig($event_id, $form)
    {
        $cacheKey = $event_id . '|' . $form;

        if (isset($this->repeatConfigCache[$cacheKey])) {
            return $this->repeatConfigCache[$cacheKey];
        }

        $sql = "
            SELECT form_name
            FROM redcap_events_repeat
            WHERE event_id = ?
        ";
        $q = db_query($sql, [$event_id]);

        $config = [
            'is_repeating'      => false,
            'repeat_instrument' => '',
            'repeat_type'       => 'none', // none | event | instrument
        ];

        if ($q) {
            while ($row = db_fetch_assoc($q)) {
                $rowForm = $row['form_name'];

                if ($rowForm === null) {
                    $config = [
                        'is_repeating'      => true,
                        'repeat_instrument' => '',
                        'repeat_type'       => 'event',
                    ];
                    break;
                }

                if ((string)$rowForm === (string)$form) {
                    $config = [
                        'is_repeating'      => true,
                        'repeat_instrument' => (string)$form,
                        'repeat_type'       => 'instrument',
                    ];
                    break;
                }
            }
        }

        $this->repeatConfigCache[$cacheKey] = $config;
        return $config;
    }

    private function getFormFieldNames($Proj, $form)
    {
        if (isset($this->formFieldsCache[$form])) {
            return $this->formFieldsCache[$form];
        }

        $fields = [];

        foreach ($Proj->metadata as $field => $meta) {
            if (($meta['form_name'] ?? '') === $form) {
                $fields[] = $field;
            }
        }

        $this->formFieldsCache[$form] = $fields;
        return $fields;
    }

    private function getInstancesForContext($project_id, $record, $event_id, $form)
    {
        $Proj = $this->project();
        $repeatConfig = $this->getRepeatConfig($event_id, $form);

        if (empty($repeatConfig['is_repeating'])) {
            return [1];
        }

        $formFields = $this->getFormFieldNames($Proj, $form);
        if (empty($formFields)) {
            return [1];
        }

        $placeholders = implode(',', array_fill(0, count($formFields), '?'));

        $params = array_merge(
            [$project_id, $record, $event_id],
            $formFields
        );

        $sql = "
            SELECT DISTINCT instance
            FROM redcap_data
            WHERE project_id = ?
              AND record = ?
              AND event_id = ?
              AND field_name IN ($placeholders)
            ORDER BY instance
        ";

        $q = db_query($sql, $params);
        $instances = [];

        if ($q) {
            while ($row = db_fetch_assoc($q)) {
                $instance = (int)($row['instance'] ?? 1);
                if ($instance < 1) {
                    $instance = 1;
                }
                $instances[] = $instance;
            }
        }

        $instances = array_values(array_unique($instances));

        if (empty($instances)) {
            $instances = [1];
        }

        return $instances;
    }

    /** ---------------------------------------------------------------------
     *  Current value / SQL evaluation / selection mode
     *  ------------------------------------------------------------------ */

    private function getCurrentValue($project_id, $record, $field, $event_id = null, $instance = 1)
    {
        $Proj = $this->project();

        if (!$Proj->longitudinal) {
            $event_id = array_key_first((array)$Proj->eventInfo);
        }

        $event_id = (int)$event_id;
        $instance = (int)($instance ?: 1);

        if ($instance > 1) {
            // Repeating context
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
                $project_id,
                $record,
                $field,
                $event_id,
                $instance
            ]);
        } else {
            // Non-repeating context: support rows stored with instance NULL or 1
            $sql = "
                SELECT value
                FROM redcap_data
                WHERE project_id = ?
                AND record = ?
                AND field_name = ?
                AND event_id = ?
                AND (instance IS NULL OR instance = 1)
                ORDER BY instance DESC
                LIMIT 1
            ";

            $q = db_query($sql, [
                $project_id,
                $record,
                $field,
                $event_id
            ]);
        }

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
                $Proj->metadata[$field]['form_name']
            );
        }

        return \getSqlFieldEnum($rawSql);
    }

    private function resolveExpectedValue(array $parsed, $selectionMode, $current = null)
    {
        $values = array_values(array_unique(array_map('strval', array_keys($parsed))));

        if (count($values) === 0) {
            return [
                'ok'     => false,
                'value'  => null,
                'reason' => 'empty_result',
            ];
        }

        if (count($values) === 1) {
            return [
                'ok'     => true,
                'value'  => $values[0],
                'reason' => 'single_result',
            ];
        }

        switch ($selectionMode) {
            case 'keep_if_valid':
                if ($current !== null && in_array((string)$current, $values, true)) {
                    return [
                        'ok'     => true,
                        'value'  => (string)$current,
                        'reason' => 'kept_existing_valid',
                    ];
                }
                return [
                    'ok'     => false,
                    'value'  => null,
                    'reason' => 'multiple_results_keep_if_valid_no_match',
                ];

            case 'first':
                return [
                    'ok'     => true,
                    'value'  => $values[0],
                    'reason' => 'multiple_results_first',
                ];

            case 'min':
                return [
                    'ok'     => true,
                    'value'  => min($values),
                    'reason' => 'multiple_results_min',
                ];

            case 'max':
                return [
                    'ok'     => true,
                    'value'  => max($values),
                    'reason' => 'multiple_results_max',
                ];

            case 'none':
            default:
                return [
                    'ok'     => false,
                    'value'  => null,
                    'reason' => 'multiple_results_disallowed',
                ];
        }
    }

    /** ---------------------------------------------------------------------
     *  Discovery engine
     *  ------------------------------------------------------------------ */

    private function discoverList($project_id, $Proj, array $sqlFields, array $options, array $records)
    {
        $items = [];
        $recordsSeen = [];

        $eventIds = $options['event_ids'];

        $this->log("Discover target records: " . count($records));

        foreach ($records as $record) {
            $recordsSeen[] = $record;

            foreach ($eventIds as $event_id) {
                foreach ($sqlFields as $sf) {
                    $field = $sf['field'];
                    $form  = $sf['form'];

                    if (!$this->formAppliesToEvent($Proj, $form, $event_id)) {
                        continue;
                    }

                    $repeatConfig = $this->getRepeatConfig($event_id, $form);
                    $instances = $this->getInstancesForContext($project_id, $record, $event_id, $form);

                    foreach ($instances as $instance) {
                        $current = $this->getCurrentValue($project_id, $record, $field, $event_id, $instance);
                        $current = ($current === null) ? '' : (string)$current;

                        $enum = $this->sqlEnumForContext(
                            $Proj,
                            $field,
                            $sf['raw_sql'],
                            $record,
                            $event_id,
                            $instance
                        );

                        if ($enum === null || $enum === false || trim((string)$enum) === '') {
                            continue;
                        }

                        $parsed = \parseEnum($enum);
                        if (!is_array($parsed) || empty($parsed)) {
                            continue;
                        }

                        $resolved = $this->resolveExpectedValue(
                            $parsed,
                            $options['selection_mode'],
                            $current
                        );

                        if (empty($resolved['ok'])) {
                            $items[] = [
                                'record'            => $record,
                                'event_id'          => $event_id,
                                'instance'          => $instance,
                                'repeat_instrument' => $repeatConfig['repeat_instrument'],
                                'field'             => $field,
                                'form'              => $form,
                                'current'           => $current,
                                'expected'          => null,
                                'raw_sql'           => $sf['raw_sql'],
                                'reason'            => $resolved['reason'],
                                'status'            => 'unresolved',
                            ];
                            continue;
                        }

                        $expected = (string)$resolved['value'];

                        if ($current !== $expected) {
                            $items[] = [
                                'record'            => $record,
                                'event_id'          => $event_id,
                                'instance'          => $instance,
                                'repeat_instrument' => $repeatConfig['repeat_instrument'],
                                'field'             => $field,
                                'form'              => $form,
                                'current'           => $current,
                                'expected'          => $expected,
                                'raw_sql'           => $sf['raw_sql'],
                                'reason'            => ($current === '' ? 'empty' : 'mismatch'),
                                'selection_reason'  => $resolved['reason'],
                                'status'            => 'fixable',
                            ];
                        }
                    }
                }
            }
        }

        return [
            'count'   => count($items),
            'items'   => $items,
            'records' => array_values(array_unique($recordsSeen)),
        ];
    }

    /** ---------------------------------------------------------------------
     *  Save payload / result classification / UI link
     *  ------------------------------------------------------------------ */

    private function buildSavePayloadRow($Proj, $record, $field, $value, $event_id = null, $repeatInstrument = '', $instance = 1)
    {
        $row = [
            $Proj->table_pk => $record,
            $field          => $value,
        ];

        if ($Proj->longitudinal && $event_id) {
            $row['redcap_event_name'] = $this->uniqueEventName($Proj, $event_id);
        }

        $instance = (int)($instance ?: 1);

        if ($repeatInstrument !== '') {
            $row['redcap_repeat_instrument'] = $repeatInstrument;
            $row['redcap_repeat_instance'] = $instance;
        } elseif ($instance > 1) {
            // Repeating event: blank instrument + instance.
            $row['redcap_repeat_instrument'] = '';
            $row['redcap_repeat_instance'] = $instance;
        }

        return $row;
    }

    private function classifySaveResult($result)
    {
        $errors = [];

        if (!empty($result['errors']) && is_array($result['errors'])) {
            $errors = $result['errors'];
        }

        if (empty($errors)) {
            return [
                'status' => 'ok',
                'error'  => '',
                'reason' => '',
            ];
        }

        $errorText = implode('; ', $errors);
        $lower = strtolower($errorText);

        $manualIndicators = [
            'not a valid category',
            'validation',
            'invalid value',
            'out of range',
        ];

        foreach ($manualIndicators as $indicator) {
            if (strpos($lower, strtolower($indicator)) !== false) {
                return [
                    'status' => 'manual',
                    'error'  => $errorText,
                    'reason' => 'save-time validation failure',
                ];
            }
        }

        return [
            'status' => 'error',
            'error'  => $errorText,
            'reason' => 'saveData returned error',
        ];
    }

    private function buildRecordLink($pid, $record, $form, $field, $event_id = null, $instance = 1)
    {
        $url = APP_PATH_WEBROOT . "DataEntry/index.php";

        $params = [
            'pid'      => $pid,
            'id'       => $record,
            'page'     => $form,
            'fldfocus' => $field,
        ];

        if (!empty($event_id)) {
            $params['event_id'] = $event_id;
        }

        if (!empty($instance) && (int)$instance > 1) {
            $params['instance'] = (int)$instance;
        }

        return $url . '?' . http_build_query($params);
    }
}
