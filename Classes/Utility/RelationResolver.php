<?php

namespace Xima\XimaTypo3Recordlist\Utility;

use Psr\Http\Message\ServerRequestInterface;
use TYPO3\CMS\Backend\Form\FormDataCompiler;
use TYPO3\CMS\Backend\Form\FormDataGroup\TcaDatabaseRecord;
use TYPO3\CMS\Backend\Utility\BackendUtility;
use TYPO3\CMS\Core\Database\Connection;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Database\Query\QueryBuilder;
use TYPO3\CMS\Core\Database\Query\Restriction\WorkspaceRestriction;
use TYPO3\CMS\Core\Imaging\IconFactory;
use TYPO3\CMS\Core\Imaging\IconSize;
use TYPO3\CMS\Core\Localization\LanguageService;
use TYPO3\CMS\Core\Localization\LanguageServiceFactory;
use TYPO3\CMS\Core\Schema\Struct\SelectItem;
use TYPO3\CMS\Core\Type\Bitmask\Permission;
use TYPO3\CMS\Core\Utility\GeneralUtility;
use TYPO3\CMS\Core\Utility\MathUtility;

class RelationResolver
{
    public function __construct(
        private readonly ConnectionPool $connectionPool,
        private readonly LanguageServiceFactory $languageServiceFactory,
        private readonly FormDataCompiler $formDataCompiler,
        private readonly IconFactory $iconFactory,
    ) {
    }

    private int $workspaceId = 0;

    /**
     * Cache of fully-processed select items per "table:pid", keyed by field name.
     *
     * @var array<string, array<string, array>>
     */
    private array $processedSelectItemsCache = [];

    /**
     * Resolve related records for display, indexed by parent UID.
     *
     * Return shape depends on storage type:
     *   - select (MM / CSV_UID / CSV_STATIC): list<array{value: string, label: string}>
     *   - group  (MM / GROUP_CSV):            array<string, list<array{value: string, label: string}>>
     *   - inline (FK / MM):                   array<string, list<array{value: string, label: string}>>
     *
     * @param array $records Full record arrays (must contain 'uid' and the column field value)
     * @return array<int, mixed> Indexed by parent UID
     */
    public function resolveForDisplay(string $parentTable, string $columnName, array $records, int $workspaceId = 0): array
    {
        $this->workspaceId = $workspaceId;

        if (empty($records)) {
            return [];
        }

        $config = $GLOBALS['TCA'][$parentTable]['columns'][$columnName]['config'] ?? [];
        $type = $config['type'] ?? '';
        $mmTable = $config['MM'] ?? '';
        $foreignTable = $config['foreign_table'] ?? '';
        $allowed = $config['allowed'] ?? '';
        $foreignField = $config['foreign_field'] ?? '';

        // Use uid of original version if in a workspace, otherwise uid
        $recordUids = array_map(function ($recordUid) {
            return ($recordUid['t3ver_oid'] ?? 0) ?: $recordUid['uid'];
        }, $records);

        // select / category + MM  →  MM branch (flat list per parent)
        if (in_array($type, ['select', 'category'], true) && $mmTable && $foreignTable && isset($GLOBALS['TCA'][$foreignTable])) {
            return $this->resolveSelectMM($config, $mmTable, $foreignTable, $recordUids);
        }

        // select + foreign_table (no MM)  →  CSV of UIDs
        if ($type === 'select' && $foreignTable && isset($GLOBALS['TCA'][$foreignTable])) {
            return $this->resolveSelectCsvUid($foreignTable, $records, $columnName);
        }

        // select (no foreign_table, no MM) / radio  →  static TCA items
        if (in_array($type, ['select', 'radio'], true)) {
            return $this->resolveSelectCsvStatic($config, $records, $columnName);
        }

        // group + MM  →  MM branch (table-keyed per parent)
        if ($type === 'group' && $mmTable) {
            return $this->resolveGroupMM($config, $mmTable, $allowed, $recordUids);
        }

        // group (no MM)  →  CSV of tableName_uid strings
        if ($type === 'group') {
            return $this->resolveGroupCsv($allowed, $records, $columnName);
        }

        // inline + MM  →  MM branch (table-keyed per parent)
        if ($type === 'inline' && $mmTable && $foreignTable && isset($GLOBALS['TCA'][$foreignTable])) {
            return $this->resolveInlineMM($config, $mmTable, $foreignTable, $recordUids);
        }

        // inline + foreign_field (no MM)  →  FK child query
        if ($type === 'inline' && $foreignField && $foreignTable && isset($GLOBALS['TCA'][$foreignTable])) {
            return $this->resolveInlineFK($config, $foreignTable, $foreignField, $recordUids, $parentTable);
        }

        // file (v13 shorthand for sys_file_reference inline)  →  normalise and resolve as FK child query
        if ($type === 'file') {
            $fileConfig = array_merge($config, [
                'foreign_table_field' => 'tablenames',
                'foreign_match_fields' => array_merge($config['foreign_match_fields'] ?? [], ['fieldname' => $columnName]),
            ]);
            return $this->resolveInlineFK($fileConfig, 'sys_file_reference', 'uid_foreign', $recordUids, $parentTable);
        }

        return [];
    }

    /**
     * Resolve filter constraint data for a relation field.
     *
     * The controller reads the result and builds the SQL constraint:
     *   - isEmpty=true    →  add "uid = 0" (no matches)
     *   - useFindInSet    →  FIND_IN_SET(findInSetValue, t1.field) > 0
     *   - parentUids      →  t1.uid IN (parentUids)
     */
    public function resolveForFilter(string $parentTable, string $columnName, string $filterValue, int $workspaceId = 0): RelationFilterResult
    {
        $this->workspaceId = $workspaceId;

        $config = $GLOBALS['TCA'][$parentTable]['columns'][$columnName]['config'] ?? [];
        $type = $config['type'] ?? '';
        $mmTable = $config['MM'] ?? '';

        // group + MM  →  parse tableName_uid, MM lookup, return parentUids
        if ($type === 'group' && $mmTable) {
            return $this->resolveGroupMMFilter($config, $mmTable, $filterValue);
        }

        // group (no MM / GROUP_CSV)  →  FIND_IN_SET with full tableName_uid string
        if ($type === 'group') {
            return new RelationFilterResult(useFindInSet: true, findInSetValue: $filterValue);
        }

        // select / category + MM  →  MM lookup, return parentUids
        // MM_opposite_field on category fields means uid_foreign=record, uid_local=category
        // comma-separated filterValue is supported (category tree can return multiple UIDs)
        if (in_array($type, ['select', 'category'], true) && $mmTable) {
            return $this->resolveSelectMMFilter($config, $mmTable, $filterValue);
        }

        // select (no MM, CSV or static) / radio  →  FIND_IN_SET with raw filter value
        if (in_array($type, ['select', 'radio'], true)) {
            return new RelationFilterResult(useFindInSet: true, findInSetValue: $filterValue);
        }

        $foreignTable = $config['foreign_table'] ?? '';
        $foreignField = $config['foreign_field'] ?? '';

        // inline + MM  →  search foreign table via searchFields, MM lookup, return parentUids
        if ($type === 'inline' && $mmTable && $foreignTable && isset($GLOBALS['TCA'][$foreignTable])) {
            return $this->resolveInlineMMFilter($config, $mmTable, $foreignTable, $filterValue);
        }

        // inline + FK  →  search foreign table via searchFields, FK lookup, return parentUids
        if ($type === 'inline' && $foreignField && $foreignTable && isset($GLOBALS['TCA'][$foreignTable])) {
            return $this->resolveInlineFKFilter($foreignTable, $foreignField, $filterValue);
        }

        return new RelationFilterResult(isEmpty: true);
    }

    /**
     * Build filter dropdown items for a group field, keyed by table name.
     *
     * Item values match the actual DB storage format so that FIND_IN_SET
     * and MM lookups align with what was submitted from the column badge click:
     *   - GROUP_CSV, default table  →  bare UID string ("26")
     *   - GROUP_CSV, other tables   →  "tableName_uid" ("pages_5")
     *   - GROUP_MM (any table)      →  "tableName_uid" (needed for MM lookup split)
     *
     * @return array<string, list<array{value: string, label: string}>>
     */
    public function resolveGroupFilterItems(string $parentTable, string $columnName, int $workspaceId = 0): array
    {
        $this->workspaceId = $workspaceId;

        $config = $GLOBALS['TCA'][$parentTable]['columns'][$columnName]['config'] ?? [];
        $allowed = $config['allowed'] ?? '';
        $mmTable = $config['MM'] ?? '';

        $allowedTables = $allowed === '*'
            ? array_keys($config['MM_oppositeUsage'] ?? [])
            : GeneralUtility::trimExplode(',', $allowed, true);

        // For GROUP_CSV (no MM) the first table is the default — its records are stored as bare UIDs
        $defaultTable = !$mmTable ? ($allowedTables[0] ?? '') : '';

        $backendUser = $GLOBALS['BE_USER'];
        $readablePages = [];
        $isPageReadable = static function (int $pageId) use ($backendUser, &$readablePages): bool {
            if ($backendUser->isAdmin() || $pageId === 0) {
                return true;
            }
            return $readablePages[$pageId] ??= (bool)BackendUtility::readPageAccess(
                $pageId,
                $backendUser->getPagePermsClause(Permission::PAGE_SHOW)
            );
        };

        $result = [];
        foreach ($allowedTables as $table) {
            if (!isset($GLOBALS['TCA'][$table]) || !$backendUser->check('tables_select', $table)) {
                continue;
            }
            $labelField = $GLOBALS['TCA'][$table]['ctrl']['label'] ?? 'uid';
            $qb = $this->getQueryBuilder($table);
            $rows = $qb->select('uid', 'pid', $labelField)
                ->from($table)
                ->executeQuery()
                ->fetchAllAssociative();

            foreach ($rows as $row) {
                $uid = (int)$row['uid'];
                if (!$isPageReadable($table === 'pages' ? $uid : (int)$row['pid'])) {
                    continue;
                }
                // Bare UID for default table in CSV storage; prefixed for all others
                $value = ($table === $defaultTable) ? (string)$uid : $table . '_' . $uid;
                $result[$table][] = [
                    'value' => $value,
                    'label' => (string)($row[$labelField] ?? ''),
                ];
            }
        }

        return $result;
    }

    /**
     * Build filter dropdown items for a select field, fully resolved through
     * FormEngine instead of a raw `foreign_table` query.
     *
     * This honours the column's complete TCA `config`: `foreign_table` +
     * `foreign_table_where` (incl. ###markers###), static `items`,
     * `itemsProcFunc`, pageTsConfig add/keep/removeItems, enable-field /
     * language / workspace restrictions, and translated labels + icons —
     * matching exactly what the edit form would offer for the field.
     *
     * @return array<string, array{value: string, label: string, icon: string}>
     */
    public function resolveSelectFilterItems(string $parentTable, string $columnName, int $pid, ServerRequestInterface $request): array
    {
        $items = $this->compileProcessedSelectItems($parentTable, $pid, $request)[$columnName] ?? null;
        if ($items === null) {
            return [];
        }

        $result = [];
        foreach ($items as $item) {
            $item = $item instanceof SelectItem ? $item->toArray() : $item;
            $value = (string)($item['value'] ?? '');
            // Skip optgroup dividers and the empty "no selection" entry
            if ($value === '' || $value === '--div--') {
                continue;
            }
            $result[$value] = [
                'value' => $value,
                'label' => (string)($item['label'] ?? $value),
                'icon' => (string)($item['icon'] ?? ''),
            ];
        }

        return $result;
    }

    /**
     * Compile a (vanilla "new") record of $table at $pid through FormEngine once
     * and return the processed `config.items` of every select column, keyed by
     * field name. Cached per "table:pid" so multiple select columns of the same
     * table share a single compilation.
     *
     * @return array<string, array> processedTca items, keyed by field name
     */
    private function compileProcessedSelectItems(string $table, int $pid, ServerRequestInterface $request): array
    {
        $cacheKey = $table . ':' . $pid;
        if (isset($this->processedSelectItemsCache[$cacheKey])) {
            return $this->processedSelectItemsCache[$cacheKey];
        }

        try {
            $formData = $this->formDataCompiler->compile(
                [
                    'request' => $request,
                    'command' => 'new',
                    'tableName' => $table,
                    'vanillaUid' => $pid,
                ],
                GeneralUtility::makeInstance(TcaDatabaseRecord::class)
            );
        } catch (\Throwable) {
            // A failed compilation must not break the module — degrade to no items.
            return $this->processedSelectItemsCache[$cacheKey] = [];
        }

        $items = [];
        foreach ($formData['processedTca']['columns'] ?? [] as $field => $fieldConfig) {
            if (isset($fieldConfig['config']['items'])) {
                $items[$field] = $fieldConfig['config']['items'];
            }
        }

        return $this->processedSelectItemsCache[$cacheKey] = $items;
    }

    // -------------------------------------------------------------------------
    // Display — private helpers
    // -------------------------------------------------------------------------

    /**
     * MM branch shared by select+MM and category (flat output, one item per parent UID).
     *
     * @return array<int, list<array{value: string, label: string}>>
     */
    private function resolveSelectMM(array $config, string $mmTable, string $foreignTable, array $recordUids): array
    {
        $labelField = $GLOBALS['TCA'][$foreignTable]['ctrl']['label'] ?? 'uid';
        $mmMatchFields = $config['MM_match_fields'] ?? [];
        $isOpposite = !empty($config['MM_opposite_field']);
        $localField = $isOpposite ? 'uid_foreign' : 'uid_local';
        $foreignField = $isOpposite ? 'uid_local' : 'uid_foreign';

        $qb = $this->getQueryBuilder($mmTable);
        $qb->select('mm.' . $localField, 'ft.uid as foreign_uid', 'ft.' . $labelField . ' as label')
            ->from($mmTable, 'mm')
            ->join('mm', $foreignTable, 'ft', $qb->expr()->eq('ft.uid', 'mm.' . $foreignField))
            ->where($qb->expr()->in('mm.' . $localField, $qb->quoteArrayBasedValueListToIntegerList($recordUids)));

        foreach ($mmMatchFields as $matchField => $matchValue) {
            $qb->andWhere($qb->expr()->eq('mm.' . $matchField, $qb->createNamedParameter($matchValue)));
        }

        $rows = $qb->executeQuery()->fetchAllAssociative();
        $iconMap = $this->resolveIconIdentifiers($foreignTable, array_column($rows, 'foreign_uid'));

        $result = [];
        foreach ($rows as $row) {
            $parentUid = (int)$row[$localField];
            $uid = (int)$row['foreign_uid'];
            $result[$parentUid][] = [
                'value' => (string)$uid,
                'label' => (string)($row['label'] ?? ''),
                'icon' => $iconMap[$uid] ?? '',
            ];
        }

        return $result;
    }

    /**
     * select + foreign_table (no MM): UIDs stored as CSV in the field.
     *
     * @return array<int, list<array{value: string, label: string}>>
     */
    private function resolveSelectCsvUid(string $foreignTable, array $records, string $columnName): array
    {
        $allUids = [];
        foreach ($records as $record) {
            foreach (GeneralUtility::trimExplode(',', (string)($record[$columnName] ?? ''), true) as $uid) {
                if (MathUtility::canBeInterpretedAsInteger($uid)) {
                    $allUids[] = (int)$uid;
                }
            }
        }
        $allUids = array_unique($allUids);
        if (empty($allUids)) {
            return [];
        }

        $labelField = $GLOBALS['TCA'][$foreignTable]['ctrl']['label'] ?? 'uid';
        $qb = $this->getQueryBuilder($foreignTable);
        $rows = $qb->select('uid', $labelField)
            ->from($foreignTable)
            ->where($qb->expr()->in('uid', $qb->quoteArrayBasedValueListToIntegerList($allUids)))
            ->executeQuery()
            ->fetchAllAssociative();

        $labelMap = [];
        foreach ($rows as $row) {
            $labelMap[(int)$row['uid']] = (string)($row[$labelField] ?? '');
        }
        $iconMap = $this->resolveIconIdentifiers($foreignTable, array_keys($labelMap));

        $result = [];
        foreach ($records as $record) {
            $raw = (string)($record[$columnName] ?? '');
            if ($raw === '') {
                continue;
            }
            $relations = [];
            foreach (GeneralUtility::trimExplode(',', $raw, true) as $uid) {
                $uid = (int)$uid;
                if (isset($labelMap[$uid])) {
                    $relations[] = ['value' => (string)$uid, 'label' => $labelMap[$uid], 'icon' => $iconMap[$uid] ?? ''];
                }
            }
            if (!empty($relations)) {
                $result[(int)(($record['t3ver_oid'] ?? 0) ?: $record['uid'])] = $relations;
            }
        }

        return $result;
    }

    /**
     * select with no foreign_table and no MM: labels from TCA items array.
     *
     * @return array<int, list<array{value: string, label: string}>>
     */
    private function resolveSelectCsvStatic(array $config, array $records, string $columnName): array
    {
        $languageService = $this->getLanguageService();
        $itemMap = [];
        foreach ($config['items'] ?? [] as $item) {
            $value = (string)($item['value'] ?? '');
            $label = (string)($item['label'] ?? '');
            if ($value !== '') {
                $itemMap[$value] = $languageService->sL($label) ?: $label;
            }
        }

        $result = [];
        foreach ($records as $record) {
            $items = GeneralUtility::trimExplode(',', (string)($record[$columnName] ?? ''), true);
            if (empty($items)) {
                continue;
            }
            $relations = [];
            foreach ($items as $value) {
                $relations[] = ['value' => $value, 'label' => $itemMap[$value] ?? $value];
            }
            $result[(int)(($record['t3ver_oid'] ?? 0) ?: $record['uid'])] = $relations;
        }

        return $result;
    }

    /**
     * group + MM: one JOIN query per allowed table, table-keyed output.
     *
     * @return array<int, array<string, list<array{value: string, label: string}>>>
     */
    private function resolveGroupMM(array $config, string $mmTable, string $allowed, array $recordUids): array
    {
        $mmMatchFields = $config['MM_match_fields'] ?? [];
        $isOpposite = !empty($config['MM_opposite_field']);
        $localField = $isOpposite ? 'uid_foreign' : 'uid_local';
        $foreignField = $isOpposite ? 'uid_local' : 'uid_foreign';

        if ($allowed === '*') {
            $allowedTables = array_keys($config['MM_oppositeUsage'] ?? []);
        } else {
            $allowedTables = GeneralUtility::trimExplode(',', $allowed, true);
        }

        $multiTable = count($allowedTables) > 1 || $allowed === '*';
        $result = [];

        foreach ($allowedTables as $relatedTable) {
            if (!$relatedTable || !isset($GLOBALS['TCA'][$relatedTable])) {
                continue;
            }
            $labelField = $GLOBALS['TCA'][$relatedTable]['ctrl']['label'] ?? 'uid';
            $qb = $this->getQueryBuilder($mmTable);
            $qb->select('mm.' . $localField, 'ft.uid as foreign_uid', 'ft.' . $labelField . ' as label')
                ->from($mmTable, 'mm')
                ->join('mm', $relatedTable, 'ft', $qb->expr()->eq('ft.uid', 'mm.' . $foreignField))
                ->where($qb->expr()->in('mm.' . $localField, $qb->quoteArrayBasedValueListToIntegerList($recordUids)));

            if ($multiTable) {
                $qb->andWhere($qb->expr()->eq('mm.tablenames', $qb->createNamedParameter($relatedTable)));
            }

            foreach ($mmMatchFields as $matchField => $matchValue) {
                $qb->andWhere($qb->expr()->eq('mm.' . $matchField, $qb->createNamedParameter($matchValue)));
            }

            $rows = $qb->executeQuery()->fetchAllAssociative();
            $iconMap = $this->resolveIconIdentifiers($relatedTable, array_column($rows, 'foreign_uid'));

            foreach ($rows as $row) {
                $parentUid = (int)$row[$localField];
                $uid = (int)$row['foreign_uid'];
                $result[$parentUid][$relatedTable][] = [
                    'value' => (string)$uid,
                    'storedValue' => $relatedTable . '_' . $uid,
                    'label' => (string)($row['label'] ?? ''),
                    'icon' => $iconMap[$uid] ?? '',
                ];
            }
        }

        return $result;
    }

    /**
     * group (no MM): CSV of tableName_uid or bare UID strings.
     *
     * Storage format per TCA docs:
     *   - Explicit: "pages_5,tt_content_12"
     *   - Bare UID (default table): "26,45" — implicitly the first table in $allowed
     *   - Mixed: "26,pages_123" — bare UID is tt_content if allowed="tt_content,pages"
     *
     * @return array<int, array<string, list<array{value: string, label: string}>>>
     */
    private function resolveGroupCsv(string $allowed, array $records, string $columnName): array
    {
        // The first table in the allowed list is the implicit default for bare UID entries
        $defaultTable = GeneralUtility::trimExplode(',', $allowed, true)[0] ?? '';

        // Parse all entries, collect UIDs per table.
        // $recordParsed stores [{uid, storedValue}] per parent+table so the original
        // DB token (bare "26" or prefixed "pages_123") is preserved for FIND_IN_SET.
        $tableUids = [];
        $recordParsed = [];

        foreach ($records as $record) {
            $raw = (string)($record[$columnName] ?? '');
            if ($raw === '') {
                continue;
            }
            foreach (GeneralUtility::trimExplode(',', $raw, true) as $entry) {
                // Bare integer UID — implicit default table (first in allowed)
                if (MathUtility::canBeInterpretedAsInteger($entry)) {
                    $uid = (int)$entry;
                    if ($uid > 0 && $defaultTable !== '') {
                        $tableUids[$defaultTable][$uid] = true;
                        $recordParsed[(int)(($record['t3ver_oid'] ?? 0) ?: $record['uid'])][$defaultTable][] = ['uid' => $uid, 'storedValue' => (string)$uid];
                    }
                    continue;
                }

                // tableName_uid format — split on last underscore to handle table names containing underscores
                $lastUnderscore = strrpos($entry, '_');
                if ($lastUnderscore === false) {
                    continue;
                }
                $tableName = substr($entry, 0, $lastUnderscore);
                $uid = (int)substr($entry, $lastUnderscore + 1);
                if ($tableName === '' || $uid === 0) {
                    continue;
                }
                $tableUids[$tableName][$uid] = true;
                $recordParsed[(int)(($record['t3ver_oid'] ?? 0) ?: $record['uid'])][$tableName][] = ['uid' => $uid, 'storedValue' => $entry];
            }
        }

        // Batch-query labels per table (one query per table)
        $labelMaps = [];
        $iconMaps = [];
        foreach ($tableUids as $tableName => $uids) {
            if (!isset($GLOBALS['TCA'][$tableName])) {
                continue;
            }
            $labelField = $GLOBALS['TCA'][$tableName]['ctrl']['label'] ?? 'uid';
            $qb = $this->getQueryBuilder($tableName);
            $rows = $qb->select('uid', $labelField)
                ->from($tableName)
                ->where($qb->expr()->in('uid', $qb->quoteArrayBasedValueListToIntegerList(array_keys($uids))))
                ->executeQuery()
                ->fetchAllAssociative();
            foreach ($rows as $row) {
                $labelMaps[$tableName][(int)$row['uid']] = (string)($row[$labelField] ?? '');
            }
            $iconMaps[$tableName] = $this->resolveIconIdentifiers($tableName, array_keys($labelMaps[$tableName] ?? []));
        }

        // Build result indexed by parent UID
        $result = [];
        foreach ($recordParsed as $parentUid => $tableData) {
            foreach ($tableData as $tableName => $entries) {
                foreach ($entries as $entry) {
                    $uid = $entry['uid'];
                    if (!isset($labelMaps[$tableName][$uid])) {
                        continue;
                    }
                    $result[$parentUid][$tableName][] = [
                        'value' => (string)$uid,
                        'storedValue' => $entry['storedValue'],
                        'label' => $labelMaps[$tableName][$uid],
                        'icon' => $iconMaps[$tableName][$uid] ?? '',
                    ];
                }
            }
        }

        return $result;
    }

    /**
     * inline + MM: JOIN mm + foreign_table, table-keyed output.
     *
     * @return array<int, array<string, list<array{value: string, label: string, state: string}>>>
     */
    private function resolveInlineMM(array $config, string $mmTable, string $foreignTable, array $recordUids): array
    {
        $labelField = $GLOBALS['TCA'][$foreignTable]['ctrl']['label'] ?? 'uid';
        $mmMatchFields = $config['MM_match_fields'] ?? [];
        $isOpposite = !empty($config['MM_opposite_field']);
        $localField = $isOpposite ? 'uid_foreign' : 'uid_local';
        $foreignField = $isOpposite ? 'uid_local' : 'uid_foreign';

        $qb = $this->getQueryBuilder($mmTable);
        $qb->select('mm.' . $localField, 'ft.uid as foreign_uid', 'ft.' . $labelField . ' as label')
            ->from($mmTable, 'mm')
            ->join('mm', $foreignTable, 'ft', $qb->expr()->eq('ft.uid', 'mm.' . $foreignField))
            ->where($qb->expr()->in('mm.' . $localField, $qb->quoteArrayBasedValueListToIntegerList($recordUids)));

        foreach ($mmMatchFields as $matchField => $matchValue) {
            $qb->andWhere($qb->expr()->eq('mm.' . $matchField, $qb->createNamedParameter($matchValue)));
        }

        $result = [];
        foreach ($qb->executeQuery()->fetchAllAssociative() as $row) {
            $parentUid = (int)$row[$localField];
            $foreignUid = (int)$row['foreign_uid'];
            $state = 'live';
            $label = (string)($row['label'] ?? '');

            if ($this->workspaceId > 0) {
                $vRow = BackendUtility::getWorkspaceVersionOfRecord($this->workspaceId, $foreignTable, $foreignUid);
                if ($vRow !== false) {
                    $label = (string)($vRow[$labelField] ?? $label);
                    if ((int)($vRow['t3ver_state'] ?? 0) === 2) {
                        $state = 'deleted';
                    } elseif ((int)($vRow['t3ver_stage'] ?? 0) === -10) {
                        $state = 'pending';
                    } else {
                        $state = 'modified';
                    }
                }
            }

            $result[$parentUid][$foreignTable][] = [
                'value' => (string)$foreignUid,
                'label' => $label,
                'state' => $state,
            ];
        }

        return $result;
    }

    /**
     * inline + foreign_field (no MM): query child table via foreign_field column.
     *
     * @return array<int, array<string, list<array{value: string, label: string, state: string}>>>
     */
    private function resolveInlineFK(array $config, string $foreignTable, string $foreignField, array $recordUids, string $parentTable): array
    {
        $foreignTableLabel = $GLOBALS['TCA'][$foreignTable]['ctrl']['label'] ?? 'uid';
        $foreignTableField = $config['foreign_table_field'] ?? '';
        $matchFields = $config['foreign_match_fields'] ?? [];

        // Query live records only. When in a workspace, exclude delete placeholders
        // (t3ver_wsid=wsId, t3ver_state=2) which otherwise appear as a duplicate
        // alongside the live record being overlaid.
        $selectFields = [$foreignField, 'uid', $foreignTableLabel];
        if ($this->workspaceId > 0) {
            $selectFields = array_merge($selectFields, ['t3ver_oid', 't3ver_state', 't3ver_stage']);
        }

        $qb = $this->connectionPool->getQueryBuilderForTable($foreignTable);
        $qb->select(...$selectFields)
            ->from($foreignTable)
            ->where($qb->expr()->in($foreignField, $qb->quoteArrayBasedValueListToIntegerList($recordUids)));

        if ($this->workspaceId > 0) {
            $qb->andWhere($qb->expr()->eq('t3ver_wsid', $qb->createNamedParameter(0, Connection::PARAM_INT)));
        }

        if ($foreignTableField) {
            $qb->andWhere($qb->expr()->eq($foreignTableField, $qb->createNamedParameter($parentTable)));
        }

        foreach ($matchFields as $matchField => $matchValue) {
            $qb->andWhere($qb->expr()->eq($matchField, $qb->createNamedParameter((string)$matchValue)));
        }

        $result = [];
        foreach ($qb->executeQuery()->fetchAllAssociative() as $row) {
            $state = 'live';

            if ($this->workspaceId > 0) {
                $vRow = BackendUtility::getWorkspaceVersionOfRecord($this->workspaceId, $foreignTable, $row['uid']);
                if ($vRow !== false) {
                    $row = $vRow;
                    if ((int)($vRow['t3ver_state'] ?? 0) === 2) {
                        $state = 'deleted';
                    } elseif ((int)($vRow['t3ver_stage'] ?? 0) === -10) {
                        $state = 'pending';
                    } else {
                        $state = 'modified';
                    }
                }
            }

            $parentUid = (int)$row[$foreignField];
            $result[$parentUid][$foreignTable][] = [
                'value' => (string)$row['uid'],
                'label' => (string)($row[$foreignTableLabel] ?? ''),
                't3ver_oid' => $row['t3ver_oid'] ?? 0,
                'state' => $state,
            ];
        }

        // Workspace-new records: children created in the workspace (t3ver_oid=0, t3ver_wsid=wsId).
        // These have no live counterpart so they are absent from the live-only query above.
        if ($this->workspaceId > 0) {
            $qbNew = $this->connectionPool->getQueryBuilderForTable($foreignTable);
            $qbNew->select($foreignField, 'uid', $foreignTableLabel)
                ->from($foreignTable)
                ->where(
                    $qbNew->expr()->in($foreignField, $qbNew->quoteArrayBasedValueListToIntegerList($recordUids)),
                    $qbNew->expr()->eq('t3ver_wsid', $qbNew->createNamedParameter($this->workspaceId, Connection::PARAM_INT)),
                    $qbNew->expr()->eq('t3ver_oid', $qbNew->createNamedParameter(0, Connection::PARAM_INT))
                );

            if ($foreignTableField) {
                $qbNew->andWhere($qbNew->expr()->eq($foreignTableField, $qbNew->createNamedParameter($parentTable)));
            }

            foreach ($matchFields as $matchField => $matchValue) {
                $qbNew->andWhere($qbNew->expr()->eq($matchField, $qbNew->createNamedParameter((string)$matchValue)));
            }

            foreach ($qbNew->executeQuery()->fetchAllAssociative() as $row) {
                $parentUid = (int)$row[$foreignField];
                $result[$parentUid][$foreignTable][] = [
                    'value' => (string)$row['uid'],
                    'label' => (string)($row[$foreignTableLabel] ?? ''),
                    't3ver_oid' => 0,
                    'state' => 'new',
                ];
            }
        }

        return $result;
    }

    // -------------------------------------------------------------------------
    // Filter — private helpers
    // -------------------------------------------------------------------------

    /**
     * group + MM filter: parse tableName_uid from filter value, query MM, return parentUids.
     */
    private function resolveGroupMMFilter(array $config, string $mmTable, string $filterValue): RelationFilterResult
    {
        $lastUnderscore = strrpos($filterValue, '_');
        if ($lastUnderscore === false) {
            return new RelationFilterResult(isEmpty: true);
        }
        $filterTableName = substr($filterValue, 0, $lastUnderscore);
        $filterUid = (int)substr($filterValue, $lastUnderscore + 1);

        $mmMatchFields = $config['MM_match_fields'] ?? [];
        $isOpposite = !empty($config['MM_opposite_field']);
        $allowed = $config['allowed'] ?? '';
        $isMultiTable = $allowed === '*' || str_contains($allowed, ',');
        $localField = $isOpposite ? 'uid_foreign' : 'uid_local';
        $foreignField = $isOpposite ? 'uid_local' : 'uid_foreign';

        $qb = $this->getQueryBuilder($mmTable);
        $qb->select($localField)
            ->from($mmTable)
            ->where($qb->expr()->eq($foreignField, $qb->createNamedParameter($filterUid, Connection::PARAM_INT)));

        if ($isMultiTable) {
            $qb->andWhere($qb->expr()->eq('tablenames', $qb->createNamedParameter($filterTableName)));
        }

        foreach ($mmMatchFields as $matchField => $matchValue) {
            $qb->andWhere($qb->expr()->eq($matchField, $qb->createNamedParameter($matchValue)));
        }

        $parentUids = array_map('intval', array_column($qb->executeQuery()->fetchAllNumeric(), 0));

        if (empty($parentUids)) {
            return new RelationFilterResult(isEmpty: true);
        }

        return new RelationFilterResult(parentUids: $parentUids);
    }

    /**
     * select / category + MM filter.
     *
     * With MM_opposite_field (as set on category fields):
     *   localField = uid_foreign (record UID), foreignField = uid_local (relation UID)
     * Supports comma-separated filterValue for category tree multi-selection.
     */
    private function resolveSelectMMFilter(array $config, string $mmTable, string $filterValue): RelationFilterResult
    {
        $mmMatchFields = $config['MM_match_fields'] ?? [];
        $isOpposite = !empty($config['MM_opposite_field']);
        $localField = $isOpposite ? 'uid_foreign' : 'uid_local';
        $foreignField = $isOpposite ? 'uid_local' : 'uid_foreign';

        $filterUids = array_map('intval', GeneralUtility::trimExplode(',', $filterValue, true));

        $qb = $this->getQueryBuilder($mmTable);
        $qb->select($localField)
            ->from($mmTable)
            ->where($qb->expr()->in($foreignField, $qb->quoteArrayBasedValueListToIntegerList($filterUids)));

        foreach ($mmMatchFields as $matchField => $matchValue) {
            $qb->andWhere($qb->expr()->eq($matchField, $qb->createNamedParameter($matchValue)));
        }

        $parentUids = array_map('intval', array_column($qb->executeQuery()->fetchAllNumeric(), 0));

        if (empty($parentUids)) {
            return new RelationFilterResult(isEmpty: true);
        }

        return new RelationFilterResult(parentUids: $parentUids);
    }

    /**
     * inline + FK filter: single query against foreign table using searchFields LIKE, selecting foreign_field directly.
     */
    private function resolveInlineFKFilter(string $foreignTable, string $foreignField, string $filterValue): RelationFilterResult
    {
        $searchFields = $this->getTcaSearchFields($foreignTable);
        if (empty($searchFields)) {
            return new RelationFilterResult(isEmpty: true);
        }

        $qb = $this->getQueryBuilder($foreignTable);
        $likeValue = $qb->createNamedParameter('%' . $qb->escapeLikeWildcards($filterValue) . '%');

        $orConstraints = [];
        foreach ($searchFields as $field) {
            $orConstraints[] = $qb->expr()->like($field, $likeValue);
        }

        $parentUids = array_unique(array_map('intval', array_column(
            $qb->select($foreignField)
                ->from($foreignTable)
                ->where($qb->expr()->or(...$orConstraints))
                ->executeQuery()
                ->fetchAllNumeric(),
            0
        )));

        if (empty($parentUids)) {
            return new RelationFilterResult(isEmpty: true);
        }

        return new RelationFilterResult(parentUids: $parentUids);
    }

    /**
     * inline + MM filter: search foreign table via TCA searchFields, return parent UIDs via MM table.
     */
    private function resolveInlineMMFilter(array $config, string $mmTable, string $foreignTable, string $filterValue): RelationFilterResult
    {
        $childUids = $this->searchForeignTableBySearchFields($foreignTable, $filterValue);
        if (empty($childUids)) {
            return new RelationFilterResult(isEmpty: true);
        }

        $mmMatchFields = $config['MM_match_fields'] ?? [];
        $isOpposite = !empty($config['MM_opposite_field']);
        $localField = $isOpposite ? 'uid_foreign' : 'uid_local';
        $foreignField = $isOpposite ? 'uid_local' : 'uid_foreign';

        $qb = $this->getQueryBuilder($mmTable);
        $qb->select($localField)
            ->from($mmTable)
            ->where($qb->expr()->in($foreignField, $qb->quoteArrayBasedValueListToIntegerList($childUids)));

        foreach ($mmMatchFields as $matchField => $matchValue) {
            $qb->andWhere($qb->expr()->eq($matchField, $qb->createNamedParameter($matchValue)));
        }

        $parentUids = array_unique(array_map('intval', array_column($qb->executeQuery()->fetchAllNumeric(), 0)));

        if (empty($parentUids)) {
            return new RelationFilterResult(isEmpty: true);
        }

        return new RelationFilterResult(parentUids: $parentUids);
    }

    /**
     * Search a table using its TCA searchFields with a LIKE %value% query on each field (OR).
     * Returns an array of matching UIDs, or an empty array if no searchFields are defined.
     *
     * @return list<int>
     */
    private function searchForeignTableBySearchFields(string $table, string $filterValue): array
    {
        $searchFields = $this->getTcaSearchFields($table);
        if (empty($searchFields)) {
            return [];
        }

        $qb = $this->getQueryBuilder($table);
        $likeValue = $qb->createNamedParameter('%' . $qb->escapeLikeWildcards($filterValue) . '%');

        $orConstraints = [];
        foreach ($searchFields as $field) {
            $orConstraints[] = $qb->expr()->like($field, $likeValue);
        }

        $rows = $qb->select('uid')
            ->from($table)
            ->where($qb->expr()->or(...$orConstraints))
            ->executeQuery()
            ->fetchAllAssociative();

        return array_map('intval', array_column($rows, 'uid'));
    }

    /**
     * @return list<string>
     */
    private function getTcaSearchFields(string $table): array
    {
        $searchFields = GeneralUtility::trimExplode(',', ($GLOBALS['TCA'][$table]['ctrl']['searchFields'] ?? ''), true);
        return empty($searchFields) ? [$GLOBALS['TCA'][$table]['ctrl']['label']] : $searchFields;
    }

    /**
     * Per-record type icons, honouring ctrl.typeicon_column (e.g. page doktype, content CType).
     *
     * @param array<int|string> $uids
     * @return array<int, string> Icon identifier indexed by record UID
     */
    private function resolveIconIdentifiers(string $table, array $uids): array
    {
        $uids = array_unique(array_map('intval', $uids));
        if ($uids === []) {
            return [];
        }

        $ctrl = $GLOBALS['TCA'][$table]['ctrl'] ?? [];
        if (!isset($ctrl['typeicon_column'])) {
            return array_fill_keys($uids, (string)($ctrl['typeicon_classes']['default'] ?? ''));
        }

        $qb = $this->getQueryBuilder($table);
        $rows = $qb->select('*')
            ->from($table)
            ->where($qb->expr()->in('uid', $qb->quoteArrayBasedValueListToIntegerList($uids)))
            ->executeQuery()
            ->fetchAllAssociative();

        $iconMap = [];
        foreach ($rows as $row) {
            $uid = (int)$row['uid'];
            if ($this->workspaceId > 0) {
                $row = BackendUtility::getWorkspaceVersionOfRecord($this->workspaceId, $table, $uid) ?: $row;
            }
            $iconMap[$uid] = $this->iconFactory->getIconForRecord($table, $row, IconSize::SMALL)->getIdentifier();
        }
        return $iconMap;
    }

    private function getQueryBuilder(string $table): QueryBuilder
    {
        $qb = $this->connectionPool->getQueryBuilderForTable($table);
        $qb->getRestrictions()->add(new WorkspaceRestriction($this->workspaceId));
        return $qb;
    }

    private function getLanguageService(): LanguageService
    {
        return $this->languageServiceFactory->createFromUserPreferences($GLOBALS['BE_USER']);
    }
}
