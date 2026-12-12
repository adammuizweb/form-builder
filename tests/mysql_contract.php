<?php
declare(strict_types=1);

$useCore = in_array('--core-env', $argv, true);
$dsn = getenv('FB_TEST_MYSQL_DSN') ?: '';
$user = getenv('FB_TEST_MYSQL_USER') ?: '';
$password = getenv('FB_TEST_MYSQL_PASSWORD') ?: '';
if ($useCore) {
    $values = [];
    foreach (file('/var/www/jyavani.lan/cfg/.env', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
        if ($line === '' || $line[0] === '#' || !str_contains($line, '=')) continue;
        [$key, $value] = explode('=', $line, 2); $values[trim($key)] = trim(trim($value), "\"'");
    }
    $dsn = 'mysql:host=' . ($values['DB_HOST'] ?? 'localhost') . ';port=' . ($values['DB_PORT'] ?? '3306') . ';charset=utf8mb4';
    $user = $values['DB_USER'] ?? ''; $password = $values['DB_PASS'] ?? $values['DB_PASSWORD'] ?? '';
}
if ($dsn === '' || (!$useCore && getenv('FB_TEST_MYSQL_ALLOW_CREATE_DATABASE') !== '1')) {
    echo "SKIP MySQL contract (use --core-env or explicit FB_TEST_MYSQL_* opt-in)\n"; exit(0);
}

$database = 'fb_contract_' . getmypid() . '_' . bin2hex(random_bytes(3));
if (preg_match('/\Afb_contract_[a-z0-9_]+\z/', $database) !== 1) throw new RuntimeException('Unsafe test database name.');
$sandbox = sys_get_temp_dir() . '/fb-mysql-' . getmypid(); mkdir($sandbox . '/plugins', 0700, true); mkdir($sandbox . '/private_files', 0700, true);
define('DASHBOARD_CONTEXT', true); define('PLUGIN_PATH', $sandbox . '/plugins');
$GLOBALS['_hooks'] = ['actions'=>[], 'filters'=>[]];
function add_action(string $name, callable $callback, int $priority = 10): void { $GLOBALS['_hooks']['actions'][$name][$priority][] = $callback; }
function add_filter(string $name, callable $callback, int $priority = 10): void { $GLOBALS['_hooks']['filters'][$name][$priority][] = $callback; }
function apply_filters(string $name, mixed $value, mixed ...$args): mixed { return $value; }
function theme_operation_holds_lock(string $key, int $mode): bool { return true; }
function register_frontend_route(string $path, callable|string $handler, array $options = []): bool { return true; }
function settings_get(PDO $pdo, string $key, ?string $default = null): ?string { return $default; }
function settings_set(PDO $pdo, string $key, ?string $value, int $autoload = 1): bool { return true; }
require dirname(__DIR__) . '/plugin.php';
require '/var/www/jyavani.lan/cfg/helpers/migration_helper.php';

$server = new PDO($dsn, $user, $password, [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_EMULATE_PREPARES=>false]);
$pdo = null; $failures = [];
$check = static function (bool $ok, string $message) use (&$failures): void { echo ($ok ? 'PASS ' : 'FAIL ') . $message . "\n"; if (!$ok) $failures[] = $message; };
try {
    $server->exec('CREATE DATABASE `' . $database . '` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
    $pdo = new PDO($dsn . ';dbname=' . $database, $user, $password, [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_EMULATE_PREPARES=>false]);
    $pdo->exec('CREATE TABLE settings (`key` varchar(191) NOT NULL PRIMARY KEY, `value` longtext NULL, autoload tinyint(1) NOT NULL DEFAULT 1) ENGINE=InnoDB');
    foreach (plugin_migrations_split_sql((string)file_get_contents(dirname(__DIR__) . '/migrations/0001-baseline.sql')) as $sql) $pdo->exec($sql);
    $check((int)$pdo->query("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN ('fb_forms','fb_fields','fb_submissions','fb_rate_limits')")->fetchColumn() === 4, 'baseline creates the complete 1.5.2 schema');
    $rateResults = [];
    foreach ([1,2,3] as $attempt) { $pdo->beginTransaction(); $rateResults[] = fb_rate_limit_check($pdo, '203.0.113.20', 'contract', 3600, 2); $rateResults[array_key_last($rateResults)]['allowed'] ? $pdo->commit() : $pdo->rollBack(); }
    $check($rateResults[0]['allowed'] && $rateResults[1]['allowed'] && !$rateResults[2]['allowed'] && $rateResults[2]['retry_after'] > 0, 'MySQL rate limit increments atomically and denies beyond the limit');
    $pdo->prepare('INSERT INTO fb_forms (slug,title,status,settings_json) VALUES (?,?,?,?)')->execute(['legacy-layout','Legacy','draft',fb_json_encode(fb_default_settings())]);
    $formId = (int)$pdo->lastInsertId();
    $insertField = $pdo->prepare("INSERT INTO fb_fields (form_id,type,label,field_key,width,sort_order) VALUES (?,'text',?,?,?,?)");
    foreach ([['a',6],['b',6],['c',8],['d',4]] as $index => [$key,$width]) $insertField->execute([$formId,strtoupper($key),$key,$width,($index + 1) * 10]);
    $load = static fn(string $path): Closure => require $path;
    $migration = $load(dirname(__DIR__) . '/migrations/0002-submission-workflow.php'); $migration($pdo);
    $rows = (int)$pdo->query("SELECT COUNT(*) FROM fb_fields WHERE form_id = {$formId} AND type = 'row'")->fetchColumn();
    $cols = (int)$pdo->query("SELECT COUNT(*) FROM fb_fields WHERE form_id = {$formId} AND type = 'col'")->fetchColumn();
    $groups = $pdo->query("SELECT f.field_key,r.id row_id FROM fb_fields f JOIN fb_fields c ON c.id=f.parent_id JOIN fb_fields r ON r.id=c.parent_id WHERE f.form_id={$formId} AND f.type='text' ORDER BY f.sort_order,f.id")->fetchAll(PDO::FETCH_KEY_PAIR);
    $check($rows === 2 && $cols === 4 && $groups['a'] === $groups['b'] && $groups['c'] === $groups['d'] && $groups['a'] !== $groups['c'], 'upgrade preserves exact 1.5.2 grouping-by-width layout');
    $migration($pdo);
    $check((int)$pdo->query("SELECT COUNT(*) FROM fb_fields WHERE form_id={$formId} AND type IN ('row','col')")->fetchColumn() === 6, 'upgrade data conversion is idempotent on rerun');
    $draftMigration = $load(dirname(__DIR__) . '/migrations/0003-visual-builder-drafts.php'); $draftMigration($pdo); $draftMigration($pdo);
    $check((int)$pdo->query("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='fb_builder_drafts'")->fetchColumn() === 1, 'visual draft migration is append-only and idempotent');
    $capacityMigration = $load(dirname(__DIR__) . '/migrations/0004-option-capacity.php'); $capacityMigration($pdo); $capacityMigration($pdo);
    $check((int)$pdo->query("SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='fb_submissions' AND INDEX_NAME='idx_fb_submission_capacity'")->fetchColumn() === 2, 'capacity migration adds one idempotent composite index');
    $check((int)$pdo->query("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME IN ('fb_import_ledger','fb_submission_imports')")->fetchColumn() === 2, 'definition and submission import ledgers are separate');
    $legacyCloseDate = '2030-01-10';
    $legacyFieldId = (int)$pdo->query("SELECT id FROM fb_fields WHERE form_id={$formId} AND field_key='a'")->fetchColumn();
    $pdo->prepare('UPDATE fb_fields SET settings_json=? WHERE id=?')->execute([fb_json_encode(['close_form_date'=>$legacyCloseDate]),$legacyFieldId]);
    $legacyDefinition = fb_export_form_definition($pdo, $formId, true);
    foreach ($legacyDefinition['form']['fields'] as &$legacyDefinitionField) if ($legacyDefinitionField['key'] === 'a') $legacyDefinitionField['settings']['close_form_date'] = $legacyCloseDate;
    unset($legacyDefinitionField);
    $legacyDefinition['form']['settings']['unsafe_code_enabled'] = false;
    $legacyPublishedHash = fb_visual_definition_hash($legacyDefinition);
    $pdo->prepare('INSERT INTO fb_builder_drafts (form_id,definition_json,revision,published_sha256,updated_by) VALUES (?,?,?,?,?)')
        ->execute([$formId,fb_json_encode($legacyDefinition),4,$legacyPublishedHash,11]);
    $availabilityMigration = $load(dirname(__DIR__) . '/migrations/0005-remove-field-close-form-date.php');
    $availabilityMigration($pdo);
    $migratedForm = fb_get_form($pdo, $formId);
    $migratedDraft = $pdo->query("SELECT definition_json,revision,published_sha256 FROM fb_builder_drafts WHERE form_id={$formId}")->fetch(PDO::FETCH_ASSOC);
    $migratedDraftDefinition = is_array($migratedDraft) ? json_decode((string)$migratedDraft['definition_json'], true, 64, JSON_THROW_ON_ERROR) : [];
    $migratedCanonical = fb_export_form_definition($pdo, $formId, true);
    $migratedCanonical['form']['settings']['unsafe_code_enabled'] = false;
    $check((fb_form_settings($migratedForm)['close_at_utc'] ?? '') === fb_legacy_close_form_date_to_utc($legacyCloseDate)
        && !str_contains((string)$pdo->query("SELECT COALESCE(settings_json,'') FROM fb_fields WHERE id={$legacyFieldId}")->fetchColumn(), 'close_form_date')
        && !str_contains(fb_json_encode($migratedDraftDefinition), 'close_form_date')
        && (int)($migratedDraft['revision'] ?? 0) === 5
        && hash_equals(fb_visual_definition_hash($migratedCanonical), (string)($migratedDraft['published_sha256'] ?? '')),
        'availability migration moves legacy deadlines and advances clean draft baselines');
    mkdir(PLUGIN_PATH . '/form-builder/migrations', 0700, true);
    foreach (glob(dirname(__DIR__) . '/migrations/*') ?: [] as $migrationFile) {
        copy($migrationFile, PLUGIN_PATH . '/form-builder/migrations/' . basename($migrationFile));
    }
    $migrationFiles = plugin_migrations_discover(PLUGIN_PATH . '/form-builder');
    plugin_migrations_ensure_table($pdo);
    $insertMigration = $pdo->prepare('INSERT INTO plugin_migrations (plugin_name,migration,checksum,applied_version) VALUES (?,?,?,?)');
    foreach (array_slice($migrationFiles, 0, 4, true) as $migrationName => $migrationFile) {
        $insertMigration->execute(['form-builder', $migrationName, $migrationFile['checksum'], '2.4.4']);
    }
    $historicalAvailabilityChecksum = '8abf68ee7a5716e6085f16f40625d10a9ddb5bd59e0c558fce980c8985c13c26';
    $insertMigration->execute(['form-builder', '0005-remove-field-close-form-date.php', $historicalAvailabilityChecksum, '2.4.8']);
    $historicalPlan = plugin_migrations_plan_already_locked($pdo, 'form-builder', '2.4.10', PLUGIN_PATH . '/form-builder');
    $invalidRepairCloseDate = '2029-02-30';
    $pdo->prepare('UPDATE fb_fields SET settings_json=? WHERE id=?')->execute([fb_json_encode(['close_form_date'=>$invalidRepairCloseDate]),$legacyFieldId]);
    try {
        plugin_migrations_run_pending_already_locked($pdo, 'form-builder', '2.4.10', PLUGIN_PATH . '/form-builder');
        $invalidRepairRejected = false;
    } catch (RuntimeException) {
        $invalidRepairRejected = true;
    }
    $failedRepairLedger = (int)$pdo->query("SELECT COUNT(*) FROM plugin_migrations WHERE plugin_name='form-builder' AND migration='0006-repair-field-close-form-date.php'")->fetchColumn();
    $failedRepairSettings = (string)$pdo->query("SELECT COALESCE(settings_json,'') FROM fb_fields WHERE id={$legacyFieldId}")->fetchColumn();
    $check($historicalPlan['pending'] === ['0006-repair-field-close-form-date.php']
        && $invalidRepairRejected && !$pdo->inTransaction() && $failedRepairLedger === 0
        && str_contains($failedRepairSettings, $invalidRepairCloseDate),
        'historical migration ledger plans only 0006 and failed repair remains atomic and retryable');
    $repairCloseDate = '2029-12-01';
    $pdo->prepare('UPDATE fb_fields SET settings_json=? WHERE id=?')->execute([fb_json_encode(['close_form_date'=>$repairCloseDate]),$legacyFieldId]);
    $repairResult = plugin_migrations_run_pending_already_locked($pdo, 'form-builder', '2.4.10', PLUGIN_PATH . '/form-builder');
    $repairAgain = plugin_migrations_run_pending_already_locked($pdo, 'form-builder', '2.4.10', PLUGIN_PATH . '/form-builder');
    $storedHistoricalChecksum = (string)$pdo->query("SELECT checksum FROM plugin_migrations WHERE plugin_name='form-builder' AND migration='0005-remove-field-close-form-date.php'")->fetchColumn();
    $repairLedger = (int)$pdo->query("SELECT COUNT(*) FROM plugin_migrations WHERE plugin_name='form-builder' AND migration='0006-repair-field-close-form-date.php'")->fetchColumn();
    $check((fb_form_settings(fb_get_form($pdo, $formId))['close_at_utc'] ?? '') === fb_legacy_close_form_date_to_utc($repairCloseDate)
        && !str_contains((string)$pdo->query("SELECT COALESCE(settings_json,'') FROM fb_fields WHERE id={$legacyFieldId}")->fetchColumn(), 'close_form_date')
        && $repairResult['applied'] === ['0006-repair-field-close-form-date.php'] && $repairAgain['applied'] === []
        && hash_equals($historicalAvailabilityChecksum, $storedHistoricalChecksum) && $repairLedger === 1,
        'Core accepts historical 0005 without rewriting it and records the append-only repair exactly once');
    $pdo->prepare('DELETE FROM fb_builder_drafts WHERE form_id=?')->execute([$formId]);
    $pdo->prepare('UPDATE fb_forms SET settings_json=? WHERE id=?')->execute([fb_json_encode(fb_default_settings()),$formId]);
    $definitionJson = (string)file_get_contents(__DIR__ . '/fixtures/generic.form.json');
    $definitionFirst = fb_upsert_form_definition($pdo, $definitionJson, null, false);
    $definitionRepeat = fb_upsert_form_definition($pdo, $definitionJson, null, false);
    $definitionFieldCount = (int)$pdo->query('SELECT COUNT(*) FROM fb_fields WHERE form_id = ' . (int)$definitionFirst['form_id'])->fetchColumn();
    $definitionStatus = $pdo->query('SELECT status FROM fb_forms WHERE id = ' . (int)$definitionFirst['form_id'])->fetchColumn();
    $check($definitionFirst['form_id'] === $definitionRepeat['form_id'] && $definitionFieldCount === 5 && $definitionStatus === 'draft', 'generic definition installs deterministically by slug and remains draft');

    $capacityDefinition = json_decode($definitionJson, true, 64, JSON_THROW_ON_ERROR);
    $capacityDefinition['definition_id'] = hash('sha256', 'form-builder:capacity-contract');
    $capacityDefinition['form']['slug'] = 'capacity-contract';
    $capacityDefinition['form']['title'] = 'Capacity contract';
    $capacityDefinition['form']['fields'][] = ['key'=>'trial_class','parent'=>'col_main','type'=>'select','label'=>'Trial class','placeholder'=>'','help'=>'','required'=>true,'width'=>12,'order'=>40,'hidden'=>false,'options'=>[['value'=>'biomedis','label'=>'Dart Mutation','price'=>0,'capacity'=>3]],'validation'=>[],'settings'=>[]];
    $capacityResult = fb_upsert_form_definition($pdo, $capacityDefinition, null, false);
    $capacityFormId = (int)$capacityResult['form_id'];
    $capacityFields = fb_flat_fields(fb_get_fields($pdo, $capacityFormId));
    $capacityInsert = $pdo->prepare('INSERT INTO fb_submissions (form_id,reference_code,workflow_status,data_json,is_deleted) VALUES (?,?,?,?,?)');
    foreach ([1,2,3] as $slot) $capacityInsert->execute([$capacityFormId,'CAP-3-' . $slot,'submitted',fb_json_encode(['trial_class'=>'biomedis']),0]);
    $check(fb_select_capacity_errors($pdo, $capacityFormId, $capacityFields, [['trial_class'=>'biomedis']], fb_default_settings()) !== [], 'capacity 3 rejects the fourth live submission');
    $pdo->prepare('UPDATE fb_submissions SET is_deleted=1 WHERE form_id=? AND reference_code=?')->execute([$capacityFormId,'CAP-3-1']);
    $check(fb_select_capacity_errors($pdo, $capacityFormId, $capacityFields, [['trial_class'=>'biomedis']], fb_default_settings()) === [], 'trashing a submission releases one capacity slot');
    $capacityOptions = [['value'=>'biomedis','label'=>'Dart Mutation','price'=>0,'capacity'=>2]];
    $pdo->prepare("UPDATE fb_fields SET options_json=? WHERE form_id=? AND field_key='trial_class'")->execute([fb_json_encode($capacityOptions),$capacityFormId]);
    $capacityFields = fb_flat_fields(fb_get_fields($pdo, $capacityFormId));
    $check(fb_select_capacity_errors($pdo, $capacityFormId, $capacityFields, [['trial_class'=>'biomedis']], fb_default_settings()) !== [], 'capacity 2 rejects a new submission while two live slots are occupied');
    $pdo->prepare('DELETE FROM fb_submissions WHERE form_id=? AND reference_code=?')->execute([$capacityFormId,'CAP-3-2']);
    $check(fb_select_capacity_errors($pdo, $capacityFormId, $capacityFields, [['trial_class'=>'biomedis']], fb_default_settings()) === []
        && fb_select_capacity_errors($pdo, $capacityFormId, $capacityFields, [['trial_class'=>'biomedis'],['trial_class'=>'biomedis']], fb_default_settings()) !== [],
        'permanent deletion releases capacity and a batch restore cannot overfill the remaining slot');
    $concurrentPdo = new PDO($dsn . ';dbname=' . $database, $user, $password, [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_EMULATE_PREPARES=>false]);
    $capacityLock = fb_acquire_form_mutation_lock($pdo, $capacityFormId);
    try { fb_acquire_form_mutation_lock($concurrentPdo, $capacityFormId, 0); $concurrentBlocked = false; } catch (UnexpectedValueException) { $concurrentBlocked = true; }
    fb_release_form_mutation_lock($pdo, $capacityLock);
    $check($concurrentBlocked, 'form-scoped advisory locking serializes concurrent capacity-increasing mutations');
    $recaptchaLock = fb_acquire_recaptcha_config_lock($pdo);
    try { fb_acquire_recaptcha_config_lock($concurrentPdo, 0); $recaptchaConcurrentBlocked = false; } catch (UnexpectedValueException) { $recaptchaConcurrentBlocked = true; }
    fb_release_recaptcha_config_lock($pdo, $recaptchaLock);
    $check($recaptchaConcurrentBlocked, 'global reCAPTCHA configuration lock serializes key and activation changes');
    $capacityFields = fb_flat_fields(fb_get_fields($pdo, $capacityFormId));
    $renamedFields = $capacityFields;
    foreach ($renamedFields as &$candidate) if ($candidate['field_key'] === 'trial_class') $candidate['field_key'] = 'renamed_trial_class';
    unset($candidate);
    try { fb_assert_capacity_configuration($pdo, $capacityFormId, $capacityFields, $renamedFields); $capacityRenameRejected = false; } catch (UnexpectedValueException) { $capacityRenameRejected = true; }
    $renamedOptions = $capacityFields;
    foreach ($renamedOptions as &$candidate) if ($candidate['field_key'] === 'trial_class') $candidate['options_json'] = fb_json_encode([['value'=>'renamed','label'=>'Dart Mutation','price'=>0,'capacity'=>2]]);
    unset($candidate);
    try { fb_assert_capacity_configuration($pdo, $capacityFormId, $capacityFields, $renamedOptions); $optionRenameRejected = false; } catch (UnexpectedValueException) { $optionRenameRejected = true; }
    $capacityInsert->execute([$capacityFormId,'CAP-2-2','submitted',fb_json_encode(['trial_class'=>'biomedis']),0]);
    $loweredFields = $capacityFields;
    foreach ($loweredFields as &$candidate) if ($candidate['field_key'] === 'trial_class') $candidate['options_json'] = fb_json_encode([['value'=>'biomedis','label'=>'Dart Mutation','price'=>0,'capacity'=>1]]);
    unset($candidate);
    try { fb_assert_capacity_configuration($pdo, $capacityFormId, $capacityFields, $loweredFields); $capacityLowerRejected = false; } catch (UnexpectedValueException) { $capacityLowerRejected = true; }
    $unlimitedFields = $capacityFields;
    foreach ($unlimitedFields as &$candidate) if ($candidate['field_key'] === 'trial_class') $candidate['options_json'] = fb_json_encode([['value'=>'biomedis','label'=>'Dart Mutation','price'=>0]]);
    unset($candidate);
    try { fb_assert_capacity_configuration($pdo, $capacityFormId, $capacityFields, $unlimitedFields); $unlimitedAccepted = true; } catch (UnexpectedValueException) { $unlimitedAccepted = false; }
    $check($capacityRenameRejected && $optionRenameRejected && $capacityLowerRejected && $unlimitedAccepted, 'live capacity identities cannot be renamed or lowered, while the same option may become unlimited');

    $keyFormId = (int)$definitionFirst['form_id'];
    $keyFields = fb_get_fields($pdo, $keyFormId);
    $pdo->prepare("INSERT INTO fb_submissions (form_id,reference_code,workflow_status,data_json,files_json,is_deleted) VALUES (?,?,'submitted',?,?,1)")
        ->execute([$keyFormId,'KEY-HISTORY-1',fb_json_encode(['email'=>'archived@example.test']),fb_json_encode(['legacy_upload'=>[]])]);
    $renamedEmailFields = $keyFields;
    foreach ($renamedEmailFields as &$candidate) if ($candidate['field_key'] === 'email') $candidate['field_key'] = 'email_new';
    unset($candidate);
    try { fb_assert_submission_field_key_transition($pdo, $keyFormId, $keyFields, $renamedEmailFields); $dataKeyRenameRejected = false; } catch (InvalidArgumentException) { $dataKeyRenameRejected = true; }
    $historicalTargetFields = $keyFields;
    foreach ($historicalTargetFields as &$candidate) if ($candidate['field_key'] === 'country') $candidate['field_key'] = 'legacy_upload';
    unset($candidate);
    try { fb_assert_submission_field_key_transition($pdo, $keyFormId, $keyFields, $historicalTargetFields); $fileKeyReuseRejected = false; } catch (InvalidArgumentException) { $fileKeyReuseRejected = true; }
    $unusedRenameFields = $keyFields;
    foreach ($unusedRenameFields as &$candidate) if ($candidate['field_key'] === 'country') $candidate['field_key'] = '123';
    unset($candidate);
    try { fb_assert_submission_field_key_transition($pdo, $keyFormId, $keyFields, $unusedRenameFields); $unusedRenameAccepted = true; } catch (InvalidArgumentException) { $unusedRenameAccepted = false; }
    $pdo->prepare("INSERT INTO fb_fields (form_id,type,label,field_key,deleted_at) VALUES (?,'text','Discarded','discarded_key',NOW())")->execute([$keyFormId]);
    $binTargetFields = $keyFields;
    foreach ($binTargetFields as &$candidate) if ($candidate['field_key'] === 'country') $candidate['field_key'] = 'discarded_key';
    unset($candidate);
    try { fb_assert_submission_field_key_transition($pdo, $keyFormId, $keyFields, $binTargetFields); $binKeyReuseRejected = false; } catch (InvalidArgumentException) { $binKeyReuseRejected = true; }
    $pdo->prepare("INSERT INTO fb_submissions (form_id,reference_code,workflow_status,data_json) VALUES (?,?,'submitted','{invalid')")->execute([$keyFormId,'KEY-HISTORY-BROKEN']);
    try { fb_assert_submission_field_key_transition($pdo, $keyFormId, $keyFields, $unusedRenameFields); $malformedHistoryRejected = false; } catch (InvalidArgumentException) { $malformedHistoryRejected = true; }
    $pdo->prepare('DELETE FROM fb_submissions WHERE form_id=? AND reference_code=?')->execute([$keyFormId,'KEY-HISTORY-BROKEN']);
    $pdo->prepare("INSERT INTO fb_submissions (form_id,reference_code,workflow_status,data_json) VALUES (?,?,'submitted',?)")->execute([$keyFormId,'KEY-HISTORY-ZERO','["legacy-zero"]']);
    try { fb_assert_submission_field_key_transition($pdo, $keyFormId, [['field_key'=>'0']], [['field_key'=>'zero']]); $legacyNumericRenameRejected = false; } catch (InvalidArgumentException) { $legacyNumericRenameRejected = true; }
    $pdo->prepare('DELETE FROM fb_submissions WHERE form_id=? AND reference_code=?')->execute([$keyFormId,'KEY-HISTORY-ZERO']);
    $identityFields = [['key'=>'alpha','identity'=>'field:9001'],['key'=>'email','identity'=>'field:9002']];
    try { fb_visual_assert_field_identity_transition($pdo, $keyFormId, $identityFields, [['key'=>'email','identity'=>'field:9001'],['key'=>'omega','identity'=>'field:9002']]); $chainedHistoricalRenameRejected = false; } catch (InvalidArgumentException) { $chainedHistoricalRenameRejected = true; }
    try { fb_visual_assert_field_identity_transition($pdo, $keyFormId, $identityFields, [['key'=>'email','identity'=>'field:9001'],['key'=>'alpha','identity'=>'field:9002']]); $swappedHistoricalRenameRejected = false; } catch (InvalidArgumentException) { $swappedHistoricalRenameRejected = true; }
    $definitionAfterBin = fb_upsert_form_definition($pdo, $definitionJson, null, false);
    $binPreserved = (int)$pdo->query("SELECT COUNT(*) FROM fb_fields WHERE form_id={$keyFormId} AND field_key='discarded_key' AND deleted_at IS NOT NULL")->fetchColumn() === 1;
    $activeDefinitionCount = (int)$pdo->query("SELECT COUNT(*) FROM fb_fields WHERE form_id={$keyFormId} AND deleted_at IS NULL")->fetchColumn();
    $check($dataKeyRenameRejected && $fileKeyReuseRejected && $unusedRenameAccepted && $binKeyReuseRejected && $malformedHistoryRejected && $legacyNumericRenameRejected && $chainedHistoricalRenameRejected && $swappedHistoricalRenameRejected,
        'field-key transitions lock object, array, chained, and swapped identities while rejecting Bin reuse and allowing unused numeric keys');
    $check($definitionAfterBin['form_id'] === $keyFormId && $binPreserved && $activeDefinitionCount === 5,
        'definition replacement preserves recoverable Bin rows while replacing only active fields');

    $draft = fb_visual_load_draft($pdo, $formId, 11, true);
    $draft['definition']['form']['title'] = 'Visual draft title';
    $savedDraft = fb_visual_save_draft($pdo, $formId, $draft['definition'], $draft['revision'], 11, true);
    $canonicalTitle = (string)$pdo->query("SELECT title FROM fb_forms WHERE id={$formId}")->fetchColumn();
    $check($draft['revision'] === 1 && str_contains($draft['preview_html'], 'data-fbv-draft-preview') && $savedDraft['revision'] === 2 && str_contains($savedDraft['preview_html'], 'Visual draft title') && $canonicalTitle === 'Legacy', 'visual autosave returns an updated inert preview without mutating canonical form data');
    try { fb_visual_save_draft($pdo, $formId, $draft['definition'], 1, 12, true); $draftConflict = false; } catch (UnexpectedValueException) { $draftConflict = true; }
    $check($draftConflict, 'stale visual autosave revisions fail closed');
    $pdo->prepare('UPDATE fb_forms SET description = ? WHERE id = ?')->execute(['Changed in Classic', $formId]);
    $changedDraft = fb_visual_load_draft($pdo, $formId, 11, true);
    $check($changedDraft['published_changed'] === true, 'visual draft detects canonical changes made after its baseline');
    $changedDraft['definition']['form']['css'] = '.protected { color: red; }';
    $draftColumn = array_values(array_filter($changedDraft['definition']['form']['fields'], static fn(array $field): bool => $field['type'] === 'col'))[0]['key'];
    $changedDraft['definition']['form']['fields'][] = ['key'=>'protected_block','parent'=>$draftColumn,'type'=>'raw_html','label'=>'','placeholder'=>'','help'=>'','required'=>false,'width'=>12,'order'=>20,'hidden'=>false,'options'=>[],'validation'=>[],'settings'=>['html'=>'<strong>Protected</strong>']];
    $unsafeDraft = fb_visual_save_draft($pdo, $formId, $changedDraft['definition'], $changedDraft['revision'], 11, true);
    $redactedDraft = fb_visual_load_draft($pdo, $formId, 12, false);
    $redactedDraft['definition']['form']['title'] = 'Safe editor title';
    $safeSave = fb_visual_save_draft($pdo, $formId, $redactedDraft['definition'], $redactedDraft['revision'], 12, false);
    $storedDraft = json_decode((string)$pdo->query("SELECT definition_json FROM fb_builder_drafts WHERE form_id={$formId}")->fetchColumn(), true, 64, JSON_THROW_ON_ERROR);
    $storedProtectedField = array_values(array_filter($storedDraft['form']['fields'], static fn(array $field): bool => $field['key'] === 'protected_block'))[0] ?? [];
    $check($unsafeDraft['revision'] === 3 && $redactedDraft['unsafe_content_protected'] === true && $redactedDraft['definition']['form']['css'] === '' && $safeSave['revision'] === 4 && $storedDraft['form']['css'] === '.protected { color: red; }' && ($storedProtectedField['settings']['html'] ?? '') === '<strong>Protected</strong>', 'editors without unsafe-code permission receive redacted drafts and preserve protected source on save');
    $removedProtectedField = $safeSave['definition'];
    $removedProtectedField['form']['fields'] = array_values(array_filter($removedProtectedField['form']['fields'], static fn(array $field): bool => $field['key'] !== 'protected_block'));
    try { fb_visual_save_draft($pdo, $formId, $removedProtectedField, $safeSave['revision'], 12, false); $unsafeRemovalRejected = false; } catch (InvalidArgumentException) { $unsafeRemovalRejected = true; }
    $newProtectedField = $safeSave['definition'];
    $newProtectedField['form']['fields'][] = ['key'=>'protected_copy','parent'=>$draftColumn,'type'=>'raw_html','label'=>'','placeholder'=>'','help'=>'','required'=>false,'width'=>12,'order'=>30,'hidden'=>false,'options'=>[],'validation'=>[],'settings'=>[]];
    try { fb_visual_save_draft($pdo, $formId, $newProtectedField, $safeSave['revision'], 12, false); $unsafeAdditionRejected = false; } catch (InvalidArgumentException) { $unsafeAdditionRejected = true; }
    $check($unsafeRemovalRejected && $unsafeAdditionRejected, 'editors without unsafe-code permission cannot add, remove, or change protected field types');
    try { fb_visual_publish_draft($pdo, $formId, $safeSave['revision'], 12, false); $stalePublishRejected = false; } catch (UnexpectedValueException) { $stalePublishRejected = true; }
    $resetDraft = fb_visual_reset_draft($pdo, $formId, $safeSave['revision'], 12, false);
    $check($stalePublishRejected && $resetDraft['revision'] === 5 && $resetDraft['published_changed'] === false && $resetDraft['has_unpublished_changes'] === false, 'publish rejects canonical drift and revision-safe reset reloads the Classic version');

    $form = fb_get_form($pdo, $formId); $fields = fb_flat_fields(fb_get_fields($pdo, $formId));
    $record = ['schema'=>1,'reference_code'=>'LEGACY-MYSQL-1','workflow_status'=>'reviewing','created_at'=>'2025-01-02 03:04:05','updated_at'=>'2025-01-03 04:05:06','notes'=>[['at'=>'2025-01-03 04:05:06','actor'=>null,'text'=>'Imported note']],'history'=>[['at'=>'2025-01-02 03:04:05','actor'=>null,'from'=>null,'to'=>'submitted','source'=>'legacy']],'source'=>['system'=>'contract'],'data'=>['a'=>'one','b'=>'two'],'files'=>[],'totals'=>[],'ip'=>null,'is_read'=>false,'is_deleted'=>false];
    $first = fb_import_legacy_submission($pdo, $formId, 'contract', 'record-1', $record);
    $repeat = fb_import_legacy_submission($pdo, $formId, 'contract', 'record-1', $record);
    $check($first['reconciled'] === false && $repeat['reconciled'] === true && $first['submission_id'] === $repeat['submission_id'], 'identical legacy import repeats reconcile transactionally');
    $record['data']['a'] = 'changed';
    try { fb_import_legacy_submission($pdo, $formId, 'contract', 'record-1', $record); $divergent = false; } catch (DomainException) { $divergent = true; }
    $check($divergent && (int)$pdo->query('SELECT COUNT(*) FROM fb_submissions WHERE form_id=' . $formId)->fetchColumn() === 1, 'divergent legacy import repeat fails closed without duplication');
    $publishFormId = (int)$definitionFirst['form_id'];
    $unsafeSettings = fb_form_settings(fb_get_form($pdo, $publishFormId));
    $unsafeSettings['unsafe_code_enabled'] = true;
    $pdo->prepare('UPDATE fb_forms SET settings_json=?,css=?,js=? WHERE id=?')->execute([fb_json_encode($unsafeSettings),'.published-unsafe{color:red}','window.publishedUnsafe=true',$publishFormId]);
    $publishDraft = fb_visual_load_draft($pdo, $publishFormId, 11, true);
    $publishDraft['definition']['form']['title'] = 'Published visual form';
    $publishDraft['definition']['form']['css'] = '.published-unsafe{color:blue}';
    $publishDraft['definition']['form']['settings']['submission_proof_enabled'] = '1';
    $publishDraft['definition']['form']['settings']['submission_proof_format'] = 'pdf';
    $publishDraft['definition']['form']['fields'][4]['label'] = 'Published email';
    $publishDraft['definition']['form']['fields'][4]['validation'] = ['maxlength'=>120,'pattern'=>'^[^ ]+@[^ ]+$'];
    $publishDraft['definition']['form']['fields'][4]['settings'] = ['align'=>'right','valign'=>'bottom'];
    $publishColumn = array_values(array_filter($publishDraft['definition']['form']['fields'], static fn(array $field): bool => $field['type'] === 'col'))[0]['key'];
    $publishDraft['definition']['form']['fields'][] = ['key'=>'proof_upload','parent'=>$publishColumn,'type'=>'file','label'=>'Proof upload','placeholder'=>'','help'=>'Legacy help','required'=>false,'width'=>12,'order'=>40,'hidden'=>false,'options'=>[],'validation'=>['max_bytes'=>1048576,'max_files'=>1,'exts'=>['pdf']],'settings'=>['upload_description_html'=>'<p>Published <strong>description</strong>.</p>','preview_mode'=>'icon']];
    $publishDraft['definition']['form']['fields'][] = ['key'=>'visual_image','parent'=>$publishColumn,'type'=>'image_block','label'=>'Visual image','placeholder'=>'','help'=>'','required'=>false,'width'=>12,'order'=>50,'hidden'=>false,'options'=>[],'validation'=>[],'settings'=>['url'=>'/static/img/visual.jpg','alt'=>'Visual image alt','caption'=>'Visual image caption','width'=>'50']];
    $publishDraft['definition']['form']['fields'][] = ['key'=>'start_date','parent'=>$publishColumn,'type'=>'date','label'=>'Start date','placeholder'=>'','help'=>'','required'=>false,'width'=>12,'order'=>55,'hidden'=>false,'options'=>[],'validation'=>[],'settings'=>[]];
    $publishDraft['definition']['form']['fields'][] = ['key'=>'visual_rich','parent'=>$publishColumn,'type'=>'richtext','label'=>'Visual rich','placeholder'=>'','help'=>'','required'=>false,'width'=>12,'order'=>60,'hidden'=>false,'options'=>[],'validation'=>[],'settings'=>['html'=>'<p>Published <strong>rich</strong> content.</p>']];
    $publishDraft['definition']['form']['fields'][] = ['key'=>'visual_raw','parent'=>$publishColumn,'type'=>'raw_html','label'=>'Visual raw','placeholder'=>'','help'=>'','required'=>false,'width'=>12,'order'=>70,'hidden'=>false,'options'=>[],'validation'=>[],'settings'=>['html'=>'<section data-visual="raw">Published raw content.</section>']];
    $publishSaved = fb_visual_save_draft($pdo, $publishFormId, $publishDraft['definition'], $publishDraft['revision'], 11, true);
    try { fb_visual_publish_draft($pdo, $publishFormId, $publishSaved['revision'], 12, false); $unsafePublishRejected = false; } catch (DomainException) { $unsafePublishRejected = true; }
    $publishedDraft = fb_visual_publish_draft($pdo, $publishFormId, $publishSaved['revision'], 11, true);
    $publishedForm = fb_get_form($pdo, $publishFormId);
    $publishedSettings = fb_form_settings($publishedForm);
    $publishedField = $pdo->query("SELECT label,validation_json,settings_json FROM fb_fields WHERE form_id={$publishFormId} AND field_key='email' AND deleted_at IS NULL")->fetch(PDO::FETCH_ASSOC);
    $publishedFieldValidation = is_array($publishedField) ? json_decode((string)$publishedField['validation_json'], true) : null;
    $publishedFieldSettings = is_array($publishedField) ? json_decode((string)$publishedField['settings_json'], true) : null;
    $publishedUpload = $pdo->query("SELECT help_text,settings_json FROM fb_fields WHERE form_id={$publishFormId} AND field_key='proof_upload' AND deleted_at IS NULL")->fetch(PDO::FETCH_ASSOC);
    $publishedUploadSettings = is_array($publishedUpload) ? json_decode((string)$publishedUpload['settings_json'], true) : null;
    $publishedImageSettingsJson = $pdo->query("SELECT settings_json FROM fb_fields WHERE form_id={$publishFormId} AND field_key='visual_image' AND deleted_at IS NULL")->fetchColumn();
    $publishedImageSettings = is_string($publishedImageSettingsJson) ? json_decode($publishedImageSettingsJson, true) : null;
    $publishedRichSettingsJson = $pdo->query("SELECT settings_json FROM fb_fields WHERE form_id={$publishFormId} AND field_key='visual_rich' AND deleted_at IS NULL")->fetchColumn();
    $publishedRawSettingsJson = $pdo->query("SELECT settings_json FROM fb_fields WHERE form_id={$publishFormId} AND field_key='visual_raw' AND deleted_at IS NULL")->fetchColumn();
    $publishedRichSettings = is_string($publishedRichSettingsJson) ? json_decode($publishedRichSettingsJson, true) : null;
    $publishedRawSettings = is_string($publishedRawSettingsJson) ? json_decode($publishedRawSettingsJson, true) : null;
    $check($unsafePublishRejected && $publishedDraft['revision'] === 3 && $publishedDraft['published_changed'] === false && $publishedDraft['has_unpublished_changes'] === false && $publishedForm['title'] === 'Published visual form' && $publishedForm['status'] === 'active' && ($publishedField['label'] ?? null) === 'Published email' && ($publishedFieldValidation['maxlength'] ?? null) === 120 && ($publishedFieldValidation['pattern'] ?? null) === '^[^ ]+@[^ ]+$' && ($publishedFieldSettings['align'] ?? null) === 'right' && ($publishedFieldSettings['valign'] ?? null) === 'bottom' && $publishedSettings['unsafe_code_enabled'] === true && $publishedSettings['submission_proof_enabled'] === '1' && $publishedSettings['submission_proof_format'] === 'pdf' && ($publishedUpload['help_text'] ?? null) === 'Legacy help' && ($publishedUploadSettings['upload_description_html'] ?? null) === '<p>Published <strong>description</strong>.</p>' && ($publishedImageSettings['url'] ?? null) === '/static/img/visual.jpg' && ($publishedImageSettings['alt'] ?? null) === 'Visual image alt' && ($publishedImageSettings['caption'] ?? null) === 'Visual image caption' && ($publishedImageSettings['width'] ?? null) === '50' && ($publishedRichSettings['html'] ?? null) === '<p>Published <strong>rich</strong> content.</p>' && ($publishedRawSettings['html'] ?? null) === '<section data-visual="raw">Published raw content.</section>' && $publishedForm['css'] === '.published-unsafe{color:blue}' && $publishedForm['js'] === 'window.publishedUnsafe=true', 'transactional publish preserves Visual validation, alignment, Image Block metadata, protected content, proof settings, and upload descriptions while requiring unsafe permission for protected changes');

    $countryIdBeforeRename = (int)$pdo->query("SELECT id FROM fb_fields WHERE form_id={$publishFormId} AND field_key='country' AND deleted_at IS NULL")->fetchColumn();
    $startDateIdBeforeRename = (int)$pdo->query("SELECT id FROM fb_fields WHERE form_id={$publishFormId} AND field_key='start_date' AND deleted_at IS NULL")->fetchColumn();
    $publishColumnId = (int)$pdo->query("SELECT id FROM fb_fields WHERE form_id={$publishFormId} AND field_key='col_main' AND deleted_at IS NULL")->fetchColumn();
    $pdo->prepare("INSERT INTO fb_fields (form_id,parent_id,type,label,field_key,settings_json,deleted_at) VALUES (?,?, 'intl_phone','Old phone','old_phone',?,NOW())")
        ->execute([$publishFormId,$publishColumnId,fb_json_encode(['country_field'=>'country'])]);
    $pdo->prepare("INSERT INTO fb_fields (form_id,parent_id,type,label,field_key,validation_json,deleted_at) VALUES (?,?, 'date','Old end date','old_end_date',?,NOW())")
        ->execute([$publishFormId,$publishColumnId,fb_json_encode(['after_field'=>'start_date'])]);
    $allowedRenameDefinition = $publishedDraft['definition'];
    foreach ($allowedRenameDefinition['form']['fields'] as &$candidate) {
        if ($candidate['key'] === 'country') $candidate['key'] = 'nation';
        if ($candidate['key'] === 'phone') $candidate['settings']['country_field'] = 'nation';
        if ($candidate['key'] === 'start_date') $candidate['key'] = 'begin_date';
    }
    unset($candidate);
    foreach ($allowedRenameDefinition['form']['settings']['translations'] as &$translation) if (isset($translation['fields']['country'])) {
        $translation['fields']['nation'] = $translation['fields']['country'];
        unset($translation['fields']['country']);
    }
    unset($translation);
    $allowedRenameDefinition['form']['fields'][] = ['key'=>'country','parent'=>$publishColumn,'type'=>'text','label'=>'New country text','placeholder'=>'','help'=>'','required'=>false,'width'=>12,'order'=>58,'hidden'=>false,'options'=>[],'validation'=>[],'settings'=>[]];
    $allowedRenameSaved = fb_visual_save_draft($pdo, $publishFormId, $allowedRenameDefinition, $publishedDraft['revision'], 11, true);
    $allowedRenameReloaded = fb_visual_load_draft($pdo, $publishFormId, 11, true);
    $reloadedNation = array_values(array_filter($allowedRenameReloaded['definition']['form']['fields'], static fn(array $field): bool => $field['key'] === 'nation'))[0] ?? [];
    $reloadedCountry = array_values(array_filter($allowedRenameReloaded['definition']['form']['fields'], static fn(array $field): bool => $field['key'] === 'country'))[0] ?? [];
    $allowedRenameResaved = fb_visual_save_draft($pdo, $publishFormId, $allowedRenameReloaded['definition'], $allowedRenameReloaded['revision'], 11, true);
    $allowedRenamePublished = fb_visual_publish_draft($pdo, $publishFormId, $allowedRenameResaved['revision'], 11, true);
    $countryIdAfterRename = (int)$pdo->query("SELECT id FROM fb_fields WHERE form_id={$publishFormId} AND field_key='nation' AND deleted_at IS NULL")->fetchColumn();
    $startDateIdAfterRename = (int)$pdo->query("SELECT id FROM fb_fields WHERE form_id={$publishFormId} AND field_key='begin_date' AND deleted_at IS NULL")->fetchColumn();
    $replacementCountryId = (int)$pdo->query("SELECT id FROM fb_fields WHERE form_id={$publishFormId} AND field_key='country' AND deleted_at IS NULL")->fetchColumn();
    $oldRenameBinCount = (int)$pdo->query("SELECT COUNT(*) FROM fb_fields WHERE form_id={$publishFormId} AND field_key IN ('country','start_date') AND deleted_at IS NOT NULL")->fetchColumn();
    $trashedPhoneSettings = json_decode((string)$pdo->query("SELECT settings_json FROM fb_fields WHERE form_id={$publishFormId} AND field_key='old_phone' AND deleted_at IS NOT NULL")->fetchColumn(), true);
    $trashedDateValidation = json_decode((string)$pdo->query("SELECT validation_json FROM fb_fields WHERE form_id={$publishFormId} AND field_key='old_end_date' AND deleted_at IS NOT NULL")->fetchColumn(), true);
    $check($allowedRenameSaved['revision'] === 4 && isset($reloadedNation['identity']) && !isset($reloadedCountry['identity']) && $allowedRenamePublished['revision'] === 6 && $countryIdAfterRename === $countryIdBeforeRename && $replacementCountryId > 0 && $replacementCountryId !== $countryIdAfterRename && $startDateIdAfterRename === $startDateIdBeforeRename && $oldRenameBinCount === 0
        && ($trashedPhoneSettings['country_field'] ?? null) === 'nation' && ($trashedDateValidation['after_field'] ?? null) === 'begin_date',
        'allowed Visual renames preserve distinct identities when reusing old keys and cascade references without Bin copies');
    $pdo->prepare("INSERT INTO fb_fields (form_id,parent_id,type,label,field_key,validation_json,deleted_at) VALUES (?,?, 'date','Chain alpha','chain_alpha',?,NOW()),(?,?, 'date','Chain beta','chain_beta',?,NOW())")
        ->execute([$publishFormId,$publishColumnId,fb_json_encode(['after_field'=>'alpha']),$publishFormId,$publishColumnId,fb_json_encode(['after_field'=>'beta'])]);
    fb_cascade_trashed_field_key_reference_map($pdo, $publishFormId, [['alpha','beta'],['beta','gamma']]);
    $chainAlphaValidation = json_decode((string)$pdo->query("SELECT validation_json FROM fb_fields WHERE form_id={$publishFormId} AND field_key='chain_alpha'")->fetchColumn(), true);
    $chainBetaValidation = json_decode((string)$pdo->query("SELECT validation_json FROM fb_fields WHERE form_id={$publishFormId} AND field_key='chain_beta'")->fetchColumn(), true);
    $check(($chainAlphaValidation['after_field'] ?? null) === 'beta' && ($chainBetaValidation['after_field'] ?? null) === 'gamma',
        'trashed reference cascades apply chained rename maps once against each original key');
    $oldEndDate = $pdo->query("SELECT * FROM fb_fields WHERE form_id={$publishFormId} AND field_key='old_end_date' AND deleted_at IS NOT NULL")->fetch(PDO::FETCH_ASSOC);
    $dateRestoreReady = is_array($oldEndDate) && fb_field_restore_dependency_error($pdo, $publishFormId, $oldEndDate) === null;
    $pdo->prepare("UPDATE fb_fields SET deleted_at=NOW() WHERE form_id=? AND field_key='begin_date' AND deleted_at IS NULL")->execute([$publishFormId]);
    $dateRestoreBlocked = is_array($oldEndDate) && fb_field_restore_dependency_error($pdo, $publishFormId, $oldEndDate) !== null;
    $pdo->prepare("UPDATE fb_fields SET deleted_at=NULL WHERE form_id=? AND field_key='begin_date' AND deleted_at IS NOT NULL")->execute([$publishFormId]);
    $check($dateRestoreReady && $dateRestoreBlocked, 'Bin restore requires every referenced Date field to remain active');
    $publishedDraft = $allowedRenamePublished;

    $historicalRenameDefinition = $publishedDraft['definition'];
    foreach ($historicalRenameDefinition['form']['fields'] as &$candidate) if ($candidate['key'] === 'email') $candidate['key'] = 'email_new';
    unset($candidate);
    $historicalRenameDefinition['form']['settings']['confirmation_email_field'] = 'email_new';
    try { fb_visual_save_draft($pdo, $publishFormId, $historicalRenameDefinition, $publishedDraft['revision'], 11, true); $historicalVisualRenameRejected = false; } catch (InvalidArgumentException) { $historicalVisualRenameRejected = true; }
    $visualImageIdBeforeDelete = (int)$pdo->query("SELECT id FROM fb_fields WHERE form_id={$publishFormId} AND field_key='visual_image' AND deleted_at IS NULL")->fetchColumn();
    $deleteDefinition = $publishedDraft['definition'];
    $deleteDefinition['form']['fields'] = array_values(array_filter($deleteDefinition['form']['fields'], static fn(array $field): bool => $field['key'] !== 'email'));
    $deleteDefinition['form']['settings']['confirmation_email_field'] = '';
    $deleteDefinition['form']['settings']['columns'] = array_values(array_filter($deleteDefinition['form']['settings']['columns'], static fn(string $key): bool => $key !== 'email'));
    foreach ($deleteDefinition['form']['settings']['translations'] as &$translation) if (is_array($translation['fields'] ?? null)) unset($translation['fields']['email']);
    unset($translation);
    $deleteSaved = fb_visual_save_draft($pdo, $publishFormId, $deleteDefinition, $publishedDraft['revision'], 11, true);
    $deletePublished = fb_visual_publish_draft($pdo, $publishFormId, $deleteSaved['revision'], 11, true);
    $emailBinCount = (int)$pdo->query("SELECT COUNT(*) FROM fb_fields WHERE form_id={$publishFormId} AND field_key='email' AND deleted_at IS NOT NULL")->fetchColumn();
    $visualImageIdAfterDelete = (int)$pdo->query("SELECT id FROM fb_fields WHERE form_id={$publishFormId} AND field_key='visual_image' AND deleted_at IS NULL")->fetchColumn();
    $historicalSubmissionCount = (int)$pdo->query("SELECT COUNT(*) FROM fb_submissions WHERE form_id={$publishFormId} AND reference_code='KEY-HISTORY-1'")->fetchColumn();
    $check($historicalVisualRenameRejected && $deletePublished['revision'] === 8 && $emailBinCount === 1 && $historicalSubmissionCount === 1 && $visualImageIdBeforeDelete === $visualImageIdAfterDelete,
        'Visual publish locks history-bound renames, moves removed fields to Bin, preserves submissions, and updates surviving rows in place');
    $publishedForm = fb_get_form($pdo, $publishFormId);

    $lifecycleDefinition = json_decode($definitionJson, true, 64, JSON_THROW_ON_ERROR);
    $lifecycleDefinition['definition_id'] = hash('sha256', 'form-builder:lifecycle-contract');
    $lifecycleDefinition['form']['slug'] = 'lifecycle-contract';
    $lifecycleDefinition['form']['title'] = 'Lifecycle contract';
    $lifecycleDefinition['form']['status'] = 'active';
    $lifecycleResult = fb_upsert_form_definition($pdo, $lifecycleDefinition, 11, false);
    $lifecycleFormId = (int)$lifecycleResult['form_id'];
    $pdo->prepare("INSERT INTO fb_submissions (form_id,reference_code,workflow_status,data_json) VALUES (?,?,'submitted',?)")->execute([$lifecycleFormId,'LIFECYCLE-1',fb_json_encode(['name'=>'Preserved'])]);
    $lifecycleForm = fb_get_form($pdo, $lifecycleFormId);
    fb_archive_form($pdo, $lifecycleForm);
    $archivedForm = fb_get_form($pdo, $lifecycleFormId);
    try { fb_archive_form($pdo, $archivedForm); $secondArchiveRejected = false; } catch (UnexpectedValueException) { $secondArchiveRejected = true; }
    $archivedDefinition = fb_export_form_definition($pdo, $lifecycleFormId);
    $archivedDefinition['form']['status'] = 'active';
    fb_upsert_form_definition($pdo, $archivedDefinition, 11, false);
    $archivedForm = fb_get_form($pdo, $lifecycleFormId);
    $lifecycleCounts = $pdo->query("SELECT (SELECT COUNT(*) FROM fb_fields WHERE form_id={$lifecycleFormId}) fields_count,(SELECT COUNT(*) FROM fb_submissions WHERE form_id={$lifecycleFormId}) submissions_count")->fetch(PDO::FETCH_ASSOC);
    fb_reactivate_form_as_draft($pdo, $archivedForm);
    $reactivatedForm = fb_get_form($pdo, $lifecycleFormId);
    try { fb_reactivate_form_as_draft($pdo, $reactivatedForm); $secondReactivateRejected = false; } catch (UnexpectedValueException) { $secondReactivateRejected = true; }
    $check($archivedForm['status'] === 'archived' && $archivedForm['deleted_at'] === null && $archivedForm['slug'] === 'lifecycle-contract'
        && (int)($lifecycleCounts['fields_count'] ?? 0) === 5 && (int)($lifecycleCounts['submissions_count'] ?? 0) === 1
        && $reactivatedForm['status'] === 'draft' && $reactivatedForm['deleted_at'] === null
        && $secondArchiveRejected && $secondReactivateRejected,
        'archive and definition import preserve form data and offline state while reactivation returns safely to draft');

    fb_archive_form($pdo, $publishedForm);
    $archivedPublishDraft = fb_visual_load_draft($pdo, $publishFormId, 11, true);
    try { fb_visual_publish_draft($pdo, $publishFormId, $archivedPublishDraft['revision'], 11, true); $archivedPublishRejected = false; } catch (UnexpectedValueException) { $archivedPublishRejected = true; }
    $archivedPublishedForm = fb_get_form($pdo, $publishFormId);
    fb_reactivate_form_as_draft($pdo, $archivedPublishedForm);
    $publishedForm = fb_get_form($pdo, $publishFormId);
    $check($archivedPublishRejected && $publishedForm['status'] === 'draft', 'Visual publishing cannot bypass archived-to-draft reactivation');

    $captchaDefinition = $lifecycleDefinition;
    $captchaDefinition['definition_id'] = hash('sha256', 'form-builder:captcha-contract');
    $captchaDefinition['form']['slug'] = 'captcha-contract';
    $captchaDefinition['form']['settings']['recaptcha'] = '1';
    try { fb_upsert_form_definition($pdo, $captchaDefinition, 11, false); $captchaImportRejected = false; } catch (InvalidArgumentException) { $captchaImportRejected = true; }
    $captchaDraft = fb_visual_load_draft($pdo, $publishFormId, 11, true);
    $captchaDraft['definition']['form']['settings']['recaptcha'] = '1';
    $captchaSaved = fb_visual_save_draft($pdo, $publishFormId, $captchaDraft['definition'], $captchaDraft['revision'], 11, true);
    try { fb_visual_publish_draft($pdo, $publishFormId, $captchaSaved['revision'], 11, true); $captchaPublishRejected = false; } catch (UnexpectedValueException) { $captchaPublishRejected = true; }
    $legacyRecaptchaSettings = fb_form_settings($reactivatedForm);
    $legacyRecaptchaSettings['recaptcha'] = '1';
    $pdo->prepare("UPDATE fb_forms SET status='active',settings_json=? WHERE id=?")->execute([fb_json_encode($legacyRecaptchaSettings),$lifecycleFormId]);
    $legacyRecaptchaForm = fb_get_form($pdo, $lifecycleFormId);
    fb_trash_form($pdo, $legacyRecaptchaForm);
    $trashedLegacyRecaptchaForm = fb_get_form($pdo, $lifecycleFormId);
    fb_restore_form($pdo, $trashedLegacyRecaptchaForm);
    $restoredLegacyRecaptchaForm = fb_get_form($pdo, $lifecycleFormId);
    $check($captchaImportRejected && $captchaPublishRejected && $restoredLegacyRecaptchaForm['status'] === 'draft', 'every activation path requires configured reCAPTCHA keys and legacy Bin restore falls back to draft');

    $deleteForm = $publishedForm;
    $storageRoot = fb_prepare_files_base_dir($deleteForm);
    $storedDirectory = fb_ensure_storage_directory($storageRoot, [(string)$publishFormId, '2026', '09']);
    $storedPath = $storedDirectory . '/delete-contract.pdf';
    file_put_contents($storedPath, '%PDF-delete-contract');
    $storedRelative = $publishFormId . '/2026/09/delete-contract.pdf';
    $pdo->prepare('INSERT INTO fb_submissions (form_id,reference_code,workflow_status,files_json) VALUES (?,?,?,?)')->execute([$publishFormId,'DELETE-CONTRACT','submitted',fb_json_encode(['attachment'=>['stored'=>$storedRelative]])]);
    fb_hard_delete_form($pdo, $deleteForm);
    $check((int)$pdo->query('SELECT COUNT(*) FROM fb_builder_drafts WHERE form_id = ' . $publishFormId)->fetchColumn() === 0 && !file_exists($storedPath) && !is_dir($storageRoot . '/' . $publishFormId), 'hard deletion removes the associated draft and recoverably cleans scoped storage');
} finally {
    $pdo = null;
    if (str_starts_with($database, 'fb_contract_')) $server->exec('DROP DATABASE IF EXISTS `' . $database . '`');
    $remove = static function (string $path) use (&$remove): void { if (is_dir($path)) { foreach (new FilesystemIterator($path) as $entry) $remove($entry->getPathname()); rmdir($path); } else unlink($path); };
    $remove($sandbox);
}
if ($failures) { fwrite(STDERR, 'MySQL contract failed: ' . implode('; ', $failures) . "\n"); exit(1); }
echo "RESULT: ALL PASS\n";
