<?php

namespace app\commands;

use Yii;
use yii\console\Controller;
use yii\console\ExitCode;
use app\services\DataPatternSamplingService;
use app\services\FolioSchemaService;

/**
 * Samples the live LDLite/MetaDB database to build data_patterns.json.
 *
 * This file documents actual column data types (especially JSON-in-text traps),
 * sample values for enum-like columns, and preferred query approaches for
 * tables that commonly cause AI-generated SQL errors.
 *
 * Usage:
 *   php yii data-patterns/generate           — full discovery
 *   php yii data-patterns/generate --force   — regenerate even if cache is fresh
 *   php yii data-patterns/location-references — refresh runtime location hierarchy cache
 *   php yii data-patterns/show               — print current patterns summary
 */
class DataPatternsController extends Controller
{
    /** @var bool Force regeneration even if cache is fresh. */
    public $force = false;

    /** @var int Max distinct values to sample for enum-like columns. */
    public $sampleLimit = 25;

    /** @inheritdoc */
    public function options($actionID)
    {
        return array_merge(parent::options($actionID), ['force', 'sampleLimit']);
    }

    /**
     * Curated list of tables to prioritise for deep sampling.
     * All other tables will also be scanned for JSON-in-text columns.
     */
    const PRIORITY_TABLES = [
        // SRS / MARC — most common source of AI confusion
        'folio_source_record.records__t',

        // Circulation
        'circulation.loan__t',
        'circulation.audit_loan__t',
        'circulation.request__t',
        'circulation.check_in__t',

        // Finance
        'invoice.invoices__t',
        'invoice.invoice_lines__t',
        'finance.transaction__t',
        'finance.budget__t',
        'finance.fund__t',
        'finance.fiscal_year__t',

        // Orders
        'orders.po_line__t',
        'orders.purchase_order__t',

        // Inventory core
        'inventory.item__t',
        'inventory.holdings_record__t',
        'inventory.instance__t',

        // Lookup/reference tables — sample enum values for these
        'inventory.material_type__t',
        'inventory.instance_type__t',
        'inventory.instance_status__t',
        'inventory.instance_format__t',
        'inventory.loan_type__t',
        'inventory.holdings_type__t',
        'inventory.call_number_type__t',
        'inventory.location__t',
        'inventory.loclibrary__t',
        'inventory.loccampus__t',
        'inventory.locinstitution__t',
        'users.groups__t',
        'finance.expense_class__t',
        'finance.fund_type__t',
        'finance.ledger__t',
        'orders.acquisitions_unit__t',
        'organizations.organizations__t',
        'feesfines.feefines__t',
        'feesfines.owners__t',
    ];

    /**
     * Columns on any table that should always be sampled for enum values
     * if they appear. These are the columns Gemini most often gets wrong.
     */
    const ENUM_COLUMN_NAMES = [
        'action', 'loan__action', 'status', 'workflow_status', 'payment_status',
        'invoice_line_status', 'record_type', 'request_type', 'item_status',
        'transaction_type', 'transaction_action', 'code', 'name', 'group',
    ];

    const ADDITIONAL_SAMPLE_COLUMNS = [
        'orders.po_line__t' => ['order_format', 'receipt_status'],
        'orders.purchase_order__t' => ['order_type', 'close_reason__reason'],
    ];

    /**
     * Manually curated preferred-approach entries for known problem tables.
     * These are injected verbatim into the generated data_patterns.json
     * and override/supplement the auto-generated content.
     */
    const PREFERRED_APPROACHES = [
        'folio_source_record.records__t' => [
            'For MARC field-level queries (find by subject, title, ISBN, check field existence), ALWAYS use marctab.mtNNN tables — e.g. marctab.mt245 for title, marctab.mt300 for physical description. marctab tables are faster and avoid JSON.',
            'Use records__t ONLY for record-level status queries: checking deleted=true, additional_info__suppress_discovery, or record_type.',
            'NEVER use -> or ->> JSONB operators on parsed_record__content — it is a TEXT column. It stores a JSON string that must be cast with ::jsonb before JSON extraction, but prefer marctab over ever doing this.',
            'To find records MISSING a MARC field: NOT EXISTS (SELECT 1 FROM marctab.mtNNN m WHERE m.instance_hrid = inst.hrid). Do NOT use LEFT JOIN ... WHERE m.srs_id IS NULL — NOT EXISTS is cleaner and lets PostgreSQL use Index Only Scan.',
            'To join records__t to inventory: external_ids_holder__instance_id = inventory.instance__t.id (UUID stored as text).',
        ],
        'circulation.loan__t' => [
            'Use ONLY for current-state queries — e.g. what is checked out RIGHT NOW (WHERE status__name = \'Open\').',
            'For counting historical checkouts, returns, or renewals, use circulation.audit_loan__t instead. loan__t stores one row per loan that is updated in place.',
            'Do NOT use for historic circulation statistics — the return_date and renewal_count only reflect the current/final state.',
        ],
        'circulation.audit_loan__t' => [
            'PREFERRED for all circulation counts and statistics. One row per loan action.',
            'Filter by loan__action: \'checkedout\' or \'checkedOutThroughOverride\' for checkouts; \'checkedin\' for returns; \'renewed\' for renewals.',
            'Join to items: JOIN inventory.item__t AS ii ON al.loan__item_id = ii.id.',
            'Use loan__loan_date for checkout date. Use created_date for the audit event timestamp.',
        ],
        'invoice.invoice_lines__t' => [
            'For campus-scoped financial queries, ALWAYS work via the subtable chain:',
            'invoice.invoice_lines__t__fund_distributions → orders.po_line__t → orders.purchase_order__t__acq_unit_ids → orders.acquisitions_unit__t.',
            'Aggregate iltfd.total * (iltfd.fund_distributions__value * 0.01) for actual spend amount. Never sum invoice header totals (inv.total).',
        ],
        'orders.acquisitions_unit__t' => [
            'The name column stores 2-letter ABBREVIATION CODES (SC, AC, MH, UM, HC, RP, YB) — NOT full campus names.',
            'Always filter with exact match: au.name = \'SC\' for Smith College. Never LOWER(au.name) = LOWER(\'Smith College\').',
        ],
        'finance.transaction__t' => [
            'Each financial transaction has a transaction_type (Encumbrance, Payment, Credit, Pending payment, Rollover encumbrance) and an amount.',
            'For actual spending, filter transaction_type = \'Payment\' or use invoice tables which are pre-joined.',
        ],
    ];

    /**
     * Generate data_patterns.json by sampling the live LDLite database.
     */
    public function actionGenerate()
    {
        if ($this->sampleLimit < 1) {
            $this->stderr("sampleLimit must be at least 1.\n");
            return ExitCode::UNSPECIFIED_ERROR;
        }

        $outPath = Yii::getAlias('@app/data/data_patterns.json');
        if (!$this->force && is_file($outPath)) {
            $existing = json_decode((string)@file_get_contents($outPath), true);
            if (is_array($existing) && !empty($existing['_discovered_at'])) {
                $age = time() - strtotime($existing['_discovered_at']);
                if ($age < 86400) {
                    $this->stdout("data_patterns.json is fresh (" . round($age / 3600, 1) . "h old). Use --force to regenerate.\n");
                    return ExitCode::OK;
                }
            }
        }

        try {
            $db = Yii::$app->folioDb;
        } catch (\Throwable $error) {
            $this->stderr("Cannot connect to FOLIO DB: " . $error->getMessage() . "\n");
            return ExitCode::UNSPECIFIED_ERROR;
        }

        $allColumns = FolioSchemaService::discoverAllColumns();
        if (empty($allColumns)) {
            $this->stderr("Column discovery returned no tables; data_patterns.json was left unchanged.\n");
            return ExitCode::UNSPECIFIED_ERROR;
        }

        $service = new DataPatternSamplingService($db, $outPath);
        try {
            $result = $service->generate(
                $allColumns,
                $this->sampleLimit,
                self::PRIORITY_TABLES,
                self::ENUM_COLUMN_NAMES,
                self::PREFERRED_APPROACHES,
                self::ADDITIONAL_SAMPLE_COLUMNS
            );
        } catch (\Throwable $error) {
            $this->stderr($error->getMessage() . "\n");
            return ExitCode::UNSPECIFIED_ERROR;
        }

        foreach ($result['diagnostics'] as $diagnostic) {
            $this->stderr($diagnostic . "\n");
        }
        $this->stdout("\nDone! Generated patterns for " . $result['tableCount'] . " tables → {$outPath}\n");
        $this->stdout("Tables with JSON-in-text warnings: " . $result['jsonTextTableCount'] . "\n");
        $this->stdout("Sampled columns: " . $result['sampledColumns'] . "\n");

        $locationReferenceCount = $this->writeLocationReferenceCache($db);
        if ($locationReferenceCount !== null) {
            $this->stdout("Location hierarchy references: {$locationReferenceCount}\n");
        } else {
            return ExitCode::UNSPECIFIED_ERROR;
        }

        return ExitCode::OK;
    }

    /**
     * Refresh only the runtime location/library/campus reference cache.
     */
    public function actionLocationReferences()
    {
        $this->stdout("Connecting to LDLite database...\n");

        try {
            $db = Yii::$app->folioDb;
        } catch (\Exception $e) {
            $this->stderr("Cannot connect to FOLIO DB: " . $e->getMessage() . "\n");
            return ExitCode::UNSPECIFIED_ERROR;
        }

        $outPath = Yii::getAlias('@runtime/cache/location_reference_cache.json');
        $locationReferenceCount = $this->writeLocationReferenceCache($db, $outPath);
        if ($locationReferenceCount === null) {
            return ExitCode::UNSPECIFIED_ERROR;
        }

        $this->stdout("Location hierarchy references: {$locationReferenceCount}\n");
        return ExitCode::OK;
    }

    /**
     * Write a compact local cache of location, library, and campus names for prompt disambiguation.
     */
    private function writeLocationReferenceCache($db, ?string $outPath = null): ?int
    {
        $outPath = $outPath ?: Yii::getAlias('@app/data/location_reference_cache.json');
        $references = [];

        try {
            $locationRows = $db->createCommand(
                "SELECT
                    'inventory.location__t' AS table_name,
                    loc.name,
                    loc.code,
                    lib.name AS library_name,
                    lib.code AS library_code,
                    camp.name AS campus_name,
                    camp.code AS campus_code
                 FROM inventory.location__t loc
                 LEFT JOIN inventory.loclibrary__t lib ON loc.library_id = lib.id
                 LEFT JOIN inventory.loccampus__t camp ON lib.campus_id = camp.id
                 WHERE loc.name IS NOT NULL AND loc.name <> ''
                 ORDER BY loc.name"
            )->queryAll();
            $this->appendLocationReferenceRows($references, $locationRows);

            $libraryRows = $db->createCommand(
                "SELECT
                    'inventory.loclibrary__t' AS table_name,
                    lib.name,
                    lib.code,
                    NULL AS library_name,
                    lib.code AS library_code,
                    camp.name AS campus_name,
                    camp.code AS campus_code
                 FROM inventory.loclibrary__t lib
                 LEFT JOIN inventory.loccampus__t camp ON lib.campus_id = camp.id
                 WHERE lib.name IS NOT NULL AND lib.name <> ''
                 ORDER BY lib.name"
            )->queryAll();
            $this->appendLocationReferenceRows($references, $libraryRows);

            $campusRows = $db->createCommand(
                "SELECT
                    'inventory.loccampus__t' AS table_name,
                    camp.name,
                    camp.code,
                    NULL AS library_name,
                    NULL AS library_code,
                    camp.name AS campus_name,
                    camp.code AS campus_code
                 FROM inventory.loccampus__t camp
                 WHERE camp.name IS NOT NULL AND camp.name <> ''
                 ORDER BY camp.name"
            )->queryAll();
            $this->appendLocationReferenceRows($references, $campusRows);
        } catch (\Exception $e) {
            $this->stderr("Failed to write location_reference_cache.json: " . $e->getMessage() . "\n");
            return null;
        }

        $output = [
            '_note' => 'Local cache of FOLIO location hierarchy names used to disambiguate NL2SQL prompts. Generated by php yii data-patterns/generate.',
            '_discovered_at' => date('c'),
            '_total' => count($references),
            'references' => $references,
        ];

        $outDir = dirname($outPath);
        if (!is_dir($outDir) && !mkdir($outDir, 0775, true) && !is_dir($outDir)) {
            $this->stderr("Failed to create {$outDir}\n");
            return null;
        }

        $written = @file_put_contents($outPath, json_encode($output, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        if ($written === false) {
            $this->stderr("Failed to write {$outPath}\n");
            return null;
        }

        return count($references);
    }

    private function appendLocationReferenceRows(array &$references, array $rows): void
    {
        foreach ($rows as $row) {
            $tableName = trim((string)($row['table_name'] ?? ''));
            $name = trim((string)($row['name'] ?? ''));
            if ($tableName === '' || $name === '') {
                continue;
            }

            $reference = [
                'table' => $tableName,
                'name' => $name,
            ];

            foreach (['code', 'library_name', 'library_code', 'campus_name', 'campus_code'] as $field) {
                $value = trim((string)($row[$field] ?? ''));
                if ($value !== '') {
                    $reference[$field] = $value;
                }
            }

            $references[] = $reference;
        }
    }

    /**
     * Print a human-readable summary of the current data_patterns.json.
     */
    public function actionShow()
    {
        $outPath = Yii::getAlias('@app/data/data_patterns.json');
        if (!file_exists($outPath)) {
            $this->stderr("data_patterns.json not found. Run: php yii data-patterns/generate\n");
            return ExitCode::UNSPECIFIED_ERROR;
        }

        $contents = @file_get_contents($outPath);
        $data = $contents === false ? null : json_decode($contents, true);
        if (!is_array($data) || !isset($data['tables']) || !is_array($data['tables'])) {
            $this->stderr("Failed to parse data_patterns.json\n");
            return ExitCode::UNSPECIFIED_ERROR;
        }

        $this->stdout("data_patterns.json — Generated: " . ($data['_discovered_at'] ?? 'unknown') . "\n");
        $this->stdout("Tables with patterns: " . count($data['tables'] ?? []) . "\n\n");

        foreach ($data['tables'] ?? [] as $tableName => $info) {
            $this->stdout("  {$tableName}\n");
            foreach ($info['columnWarnings'] ?? [] as $col => $warn) {
                $this->stdout("    ⚠️  {$col}: {$warn}\n");
            }
            foreach ($info['sampleValues'] ?? [] as $col => $vals) {
                $preview = implode(', ', array_slice($vals, 0, 5));
                $more = count($vals) > 5 ? ' (+' . (count($vals) - 5) . ' more)' : '';
                $complete = $info['sampleComplete'][$col] ?? null;
                $status = $complete === true ? 'complete' : ($complete === false ? 'truncated' : 'unknown');
                $this->stdout("    📋 {$col} ({$status}): [{$preview}{$more}]\n");
            }
            foreach ($info['preferredApproach'] ?? [] as $line) {
                $this->stdout("    ✅ {$line}\n");
            }
            $this->stdout("\n");
        }

        return ExitCode::OK;
    }

}
