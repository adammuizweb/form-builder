<?php
declare(strict_types=1);

$sandbox = sys_get_temp_dir() . '/fb-contract-' . getmypid();
mkdir($sandbox . '/plugins/form-builder/migrations', 0700, true);
foreach (glob(dirname(__DIR__) . '/migrations/*') ?: [] as $migration) copy($migration, $sandbox . '/plugins/form-builder/migrations/' . basename($migration));
define('DASHBOARD_CONTEXT', true);
define('PLUGIN_PATH', $sandbox . '/plugins');
$GLOBALS['_hooks'] = ['actions'=>[], 'filters'=>[]]; $GLOBALS['_routes'] = [];
function add_action(string $name, callable $callback, int $priority = 10): void { $GLOBALS['_hooks']['actions'][$name][$priority][] = $callback; }
function add_filter(string $name, callable $callback, int $priority = 10): void { $GLOBALS['_hooks']['filters'][$name][$priority][] = $callback; }
function apply_filters(string $name, mixed $value, mixed ...$args): mixed { foreach ($GLOBALS['_hooks']['filters'][$name] ?? [] as $callbacks) foreach ($callbacks as $callback) $value = $callback($value, ...$args); return $value; }
function register_frontend_route(string $path, callable|string $handler, array $options = []): bool { $GLOBALS['_routes'][$path] = $options; return true; }
function register_editor_reference_provider(string $id, callable $provider): bool { $GLOBALS['_editor_reference_providers'][$id] = $provider; return true; }
function settings_get(PDO $pdo, string $key, ?string $default = null): ?string { return $GLOBALS['_settings'][$key] ?? $default; }
function settings_set(PDO $pdo, string $key, ?string $value, int $autoload = 1): bool { $GLOBALS['_settings'][$key] = $value; return true; }
function stateless_csrf_token(): string { return 'core-stateless-token'; }
function stateless_csrf_check(?string $token, int $ttl = 300): bool { return $token === 'core-stateless-token'; }
function current_user_id(): int { return (int)($GLOBALS['_uid'] ?? 0); }
function user_can(PDO $pdo, int $uid, string $permission): bool { $GLOBALS['_user_can_calls'] = (int)($GLOBALS['_user_can_calls'] ?? 0) + 1; return !empty($GLOBALS['_permissions'][$uid][$permission]); }
function authorization_actor(PDO $pdo, int $uid): ?array {
    if (!isset($GLOBALS['_actors'][$uid])) return null;
    return ['roles' => array_map(static fn(string $slug): array => ['slug' => $slug], $GLOBALS['_actors'][$uid])];
}
require dirname(__DIR__) . '/plugin.php';
$migrationHelper = getenv('JYAVANI_MIGRATION_HELPER') ?: '/var/www/jyavani.lan/cfg/helpers/migration_helper.php';
require $migrationHelper;

$failures = [];
$check = static function (bool $ok, string $message) use (&$failures): void { echo ($ok ? 'PASS ' : 'FAIL ') . $message . "\n"; if (!$ok) $failures[] = $message; };
$rejects = static function (callable $callback): bool { try { $callback(); return false; } catch (InvalidArgumentException|JsonException) { return true; } };

$check(fb_normalize_slug(' New Form-2 ') === 'new_form-2'
    && fb_normalize_slug('new_form_2') === 'new_form_2'
    && fb_normalize_key('New Form-2') === 'new_form_2',
    'form slugs preserve hyphens independently from field-key normalization');
$slugPdo = new PDO('sqlite::memory:');
$slugPdo->exec('CREATE TABLE fb_forms (id INTEGER PRIMARY KEY, slug TEXT UNIQUE)');
$slugPdo->exec("INSERT INTO fb_forms (id,slug) VALUES (2,'new_form-2'),(3,'occupied')");
$longSlug = str_repeat('a', 80);
$slugPdo->prepare('INSERT INTO fb_forms (id,slug) VALUES (?,?)')->execute([4, $longSlug]);
$check(fb_unique_form_slug($slugPdo, 'new_form-2', 2) === 'new_form-2'
    && fb_unique_form_slug($slugPdo, 'occupied') === 'occupied-2'
    && fb_unique_form_slug($slugPdo, $longSlug) === str_repeat('a', 78) . '-2',
    'draft-to-active saves retain the current slug and genuine conflicts stay unique within 80 characters');
$preparedBase = fb_prepare_files_base_dir([]);
$check(fb_project_root() === realpath($sandbox)
    && $preparedBase === realpath($sandbox) . '/private_files/form-builder'
    && fb_files_base_dir([]) === $preparedBase
    && is_writable($preparedBase),
    'storage safely provisions a writable PROJECT_ROOT/private_files/form-builder namespace');
$check(($GLOBALS['_routes']['form-submit']['match'] ?? null) === 'exact'
    && ($GLOBALS['_routes']['form-submit']['methods'] ?? null) === ['POST']
    && ($GLOBALS['_routes']['fb-builder']['methods'] ?? null) === ['POST']
    && ($GLOBALS['_routes']['fb-visual-builder']['match'] ?? null) === 'exact'
    && ($GLOBALS['_routes']['fb-visual-builder']['methods'] ?? null) === ['POST']
    && ($GLOBALS['_routes']['fb-visual-preview']['match'] ?? null) === 'exact'
    && ($GLOBALS['_routes']['fb-visual-preview']['methods'] ?? null) === ['GET'],
    'runtime route registration is exact and method-aware');
$formAccess = ['created_by'=>1,'access_json'=>fb_json_encode(['owner'=>1,'roles'=>['international-editor'],'users'=>[2],'submissions'=>['roles'=>['international-reviewer'],'users'=>[3]]])];
$GLOBALS['_actors'] = [1=>['admin'],2=>['author'],3=>['author'],4=>['international-reviewer'],5=>['author'],6=>['admin']];
foreach ([1,2,3,4,5,6] as $accessUid) $GLOBALS['_permissions'][$accessUid]['plugin.form-builder.workspace.access'] = true;
$GLOBALS['_permissions'][6]['plugin.form-builder.forms.manage-any'] = true;
$GLOBALS['_permissions'][6]['plugin.form-builder.submissions.manage'] = true;
$check(fb_can_access_form(new PDO('sqlite::memory:'), $formAccess, 1)
    && fb_can_access_form(new PDO('sqlite::memory:'), $formAccess, 2)
    && !fb_can_access_form(new PDO('sqlite::memory:'), $formAccess, 3),
    'form owner and explicit editors can edit while submission-only viewers cannot');
$check(fb_can_view_submissions(new PDO('sqlite::memory:'), $formAccess, 1)
    && fb_can_view_submissions(new PDO('sqlite::memory:'), $formAccess, 3)
    && fb_can_view_submissions(new PDO('sqlite::memory:'), $formAccess, 4)
    && !fb_can_view_submissions(new PDO('sqlite::memory:'), $formAccess, 2)
    && !fb_can_view_submissions(new PDO('sqlite::memory:'), $formAccess, 5),
    'submission ACL grants only the named users and roles without inheriting editor access');
$check(fb_can_view_submissions(new PDO('sqlite::memory:'), $formAccess, 6)
    && fb_can_manage_submissions(new PDO('sqlite::memory:'), $formAccess, 6)
    && !fb_can_manage_submissions(new PDO('sqlite::memory:'), $formAccess, 3),
    'global submission managers retain full access while scoped viewers remain read-only');
$embedPdo = new PDO('sqlite::memory:');
$embedPdo->exec('CREATE TABLE fb_forms (id INTEGER PRIMARY KEY, title TEXT, slug TEXT, status TEXT, deleted_at TEXT, created_by INTEGER, access_json TEXT)');
$insertEmbed = $embedPdo->prepare('INSERT INTO fb_forms (id,title,slug,status,deleted_at,created_by,access_json) VALUES (?,?,?,?,?,?,?)');
$insertEmbed->execute([1, '<Draft Form>', 'draft-form', 'draft', null, 1, fb_json_encode(['owner'=>1])]);
$insertEmbed->execute([2, 'Archived Form', 'archived-form', 'archived', null, 1, fb_json_encode(['owner'=>1])]);
$insertEmbed->execute([3, 'Trashed Form', 'trashed-form', 'active', '2026-09-19 10:00:00', 1, fb_json_encode(['owner'=>1])]);
$embedPdo->beginTransaction();
for ($formId = 100; $formId <= 1100; $formId++) {
    $insertEmbed->execute([$formId, 'Inaccessible ' . $formId, 'inaccessible-' . $formId, 'active', null, 99, fb_json_encode(['owner'=>99])]);
}
$embedPdo->commit();
$GLOBALS['_uid'] = 1;
$GLOBALS['_user_can_calls'] = 0;
$referenceProvider = $GLOBALS['_editor_reference_providers']['form-builder'] ?? null;
$referenceConfig = is_callable($referenceProvider) ? $referenceProvider($embedPdo, [
    'surface' => 'content',
    'actor_id' => 1,
    'admin_base_path' => '/dashboard',
    'can_update' => true,
    'content' => '[form slug="draft-form"]',
]) : null;
$referenceAuthorizationCalls = (int)$GLOBALS['_user_can_calls'];
$mismatchedActorReference = is_callable($referenceProvider) ? $referenceProvider($embedPdo, [
    'surface' => 'content',
    'actor_id' => 2,
    'admin_base_path' => '/dashboard',
    'can_update' => true,
]) : null;
$readOnlyReference = is_callable($referenceProvider) ? $referenceProvider($embedPdo, [
    'surface' => 'content',
    'actor_id' => 1,
    'admin_base_path' => '/dashboard',
    'can_update' => false,
]) : null;
$unsupportedReference = is_callable($referenceProvider) ? $referenceProvider($embedPdo, [
    'surface' => 'custom',
    'actor_id' => 1,
    'admin_base_path' => '/dashboard',
    'can_update' => true,
]) : null;
$themeReference = is_callable($referenceProvider) ? $referenceProvider($embedPdo, [
    'surface' => 'theme_content',
    'admin_base_path' => '/dashboard',
    'can_edit_executable' => true,
    'content' => '[form slug="draft-form"]',
]) : null;
$GLOBALS['_uid'] = 3;
$inaccessibleReference = is_callable($referenceProvider) ? $referenceProvider($embedPdo, [
    'surface' => 'content',
    'actor_id' => 3,
    'admin_base_path' => '/dashboard',
    'can_update' => true,
]) : null;
$GLOBALS['_uid'] = 7;
$missingWorkspaceReference = is_callable($referenceProvider) ? $referenceProvider($embedPdo, [
    'surface' => 'content',
    'actor_id' => 7,
    'admin_base_path' => '/dashboard',
    'can_update' => true,
]) : null;
$GLOBALS['_uid'] = 1;
$draftReference = $referenceConfig['entries']['draft-form'] ?? [];
$archivedReference = $referenceConfig['entries']['archived-form'] ?? [];
$check(($referenceConfig['syntax'] ?? null) === 'shortcode'
    && ($referenceConfig['shortcode'] ?? null) === 'form'
    && ($referenceConfig['attribute'] ?? null) === 'slug'
    && ($referenceConfig['normalize'] ?? null) === 'exact'
    && ($referenceConfig['trim'] ?? null) === false
    && array_key_first($referenceConfig['entries'] ?? []) === 'draft-form'
    && ($draftReference['title'] ?? null) === '<Draft Form>'
    && str_contains((string)($draftReference['url'] ?? ''), 'page=admin%2Ftools%2Fform-builder%2Feditor')
    && str_contains((string)($draftReference['url'] ?? ''), 'id=1')
    && ($archivedReference['action_label'] ?? null) === 'Open archive'
    && str_contains((string)($archivedReference['url'] ?? ''), 'scope=archived')
    && !str_contains((string)($archivedReference['url'] ?? ''), 'form-builder%2Feditor')
    && !isset($referenceConfig['entries']['trashed-form'])
    && $referenceAuthorizationCalls === 2
    && $mismatchedActorReference === null
    && $readOnlyReference === null
    && $unsupportedReference === null
    && isset($themeReference['entries']['draft-form'])
    && $inaccessibleReference === null
    && $missingWorkspaceReference === null,
    'authorized referenced forms are prioritized with bounded authorization while denied surfaces and actors expose nothing');
$draftEmbed = fb_render_embed($embedPdo, 'draft-form');
$archivedEmbed = fb_render_embed($embedPdo, 'archived-form');
$trashedEmbed = fb_render_embed($embedPdo, 'trashed-form');
$GLOBALS['_uid'] = 0;
$publicEmbed = fb_render_embed($embedPdo, 'draft-form');
$GLOBALS['_uid'] = 6;
$missingEmbed = fb_render_embed($embedPdo, 'missing-form');
$check(str_contains($draftEmbed, '<strong>Form Draft</strong>') && str_contains($draftEmbed, '&lt;Draft Form&gt;')
    && str_contains($archivedEmbed, '<strong>Form Archived</strong>')
    && str_contains($trashedEmbed, '<strong>Form Trashed</strong>')
    && $publicEmbed === '<!-- form unavailable -->'
    && str_contains($missingEmbed, '<strong>Form Not Found</strong>'),
    'authorized editors see escaped inactive, trashed, or missing embed diagnostics while visitors receive no inactive form');
$serverBackup = $_SERVER; $_SERVER['REMOTE_ADDR'] = '203.0.113.10'; $_SERVER['HTTP_X_FORWARDED_FOR'] = '198.51.100.9';
$context = fb_public_ctx(new PDO('sqlite::memory:')); $_SERVER = $serverBackup;
$check($context === ['csrf'=>'core-stateless-token','ip'=>'203.0.113.10'] && fb_csrf_check('', 'core-stateless-token'), 'public context uses Core stateless CSRF and ignores untrusted forwarding headers');
$token = fb_started_token(new PDO('sqlite::memory:'), 7, 'fr-ca');
$check(fb_started_check(new PDO('sqlite::memory:'), 7, $token, 0, 'fr-ca') && !fb_started_check(new PDO('sqlite::memory:'), 7, $token, 0, 'ja'), 'signed start token binds any valid rendered locale');
$migrations = plugin_migrations_discover($sandbox . '/plugins/form-builder');
$check(array_keys($migrations) === ['0001-baseline.sql','0002-submission-workflow.php','0003-visual-builder-drafts.php','0004-option-capacity.php','0005-remove-field-close-form-date.php','0006-repair-field-close-form-date.php'], 'Core discovers the final append-only migration filenames');
$historicalAvailabilityChecksums = [
    '7adb9a762955c60ab314acbb221f51b24e4d9c9d1bb926080e742a273c59403d',
    '89298843a9423373a0a43e1eceee5b6848d7b3bb611756a0926f10e496a210eb',
    '63b8e6e8de3c347b95817bc4a4e389c21b690363e9689ca1c05fb8d32e3fef66',
    '8abf68ee7a5716e6085f16f40625d10a9ddb5bd59e0c558fce980c8985c13c26',
];
$historicalAvailabilityAccepted = true;
foreach ($historicalAvailabilityChecksums as $checksum) {
    $historicalAvailabilityAccepted = $historicalAvailabilityAccepted
        && plugin_migration_checksum_matches_history('form-builder', '0005-remove-field-close-form-date.php', $checksum, $migrations['0005-remove-field-close-form-date.php']);
}
$check($historicalAvailabilityAccepted, 'Core accepts every published availability migration checksum only against canonical 0005 content');

$pathBase = fb_files_base_dir([]); mkdir($pathBase . '/1', 0750); file_put_contents($pathBase . '/1/test.pdf', '%PDF-contract');
$check(fb_contained_path($pathBase, '1/test.pdf', true) === realpath($pathBase . '/1/test.pdf') && fb_contained_path($pathBase, '../private_files/secret', false) === null && fb_contained_path($pathBase, '/etc/passwd', true) === null, 'private path containment accepts only contained regular paths and returns the resolved file');
$safeDirectory = fb_ensure_storage_directory($pathBase, ['2', '2026', '09']);
$check($safeDirectory === $pathBase . '/2/2026/09' && is_dir($safeDirectory) && is_writable($safeDirectory), 'private upload directories are created writable and one contained component at a time');
$symlinkTarget = $sandbox . '/symlink-target'; mkdir($symlinkTarget, 0700); symlink($symlinkTarget, $pathBase . '/3');
try { fb_ensure_storage_directory($pathBase, ['3', '2026']); $symlinkRejected = false; } catch (RuntimeException) { $symlinkRejected = true; }
$check($symlinkRejected, 'private upload directory creation rejects symlinked components');
$check(fb_rate_limit_check(new PDO('sqlite::memory:'), '203.0.113.10', 'test', 60, 1)['allowed'] === false, 'rate limiting fails closed on storage errors');
$GLOBALS['_settings'][FB_SECRET_KEY] = str_repeat('s', 64);
$successTokenPdo = new PDO('sqlite::memory:');
$successToken = fb_success_token($successTokenPdo, 7, 'FB-ABC123', time());
$check(fb_success_token_check($successTokenPdo, 7, 'FB-ABC123', $successToken)
    && !fb_success_token_check($successTokenPdo, 7, 'FB-DIFFERENT', $successToken)
    && !fb_success_token_check($successTokenPdo, 7, 'FB-ABC123', fb_success_token($successTokenPdo, 7, 'FB-ABC123', time() - 7201))
    && fb_safe_return_url('/apply/?fb_status=ok&fb_success=secret&keep=yes') === '/apply/?keep=yes',
    'success detail tokens bind the form and reference, expire, and are removed from return URLs');
$proofDefaults = fb_default_settings();
$normalizedProofSettings = fb_form_settings(['settings_json'=>fb_json_encode(['submission_proof_enabled'=>'invalid','submission_proof_format'=>'svg','success_message_case'=>'invalid'])]);
$check($proofDefaults['submission_proof_enabled'] === '0' && $proofDefaults['submission_proof_format'] === 'png'
    && $normalizedProofSettings['submission_proof_enabled'] === '0' && $normalizedProofSettings['submission_proof_format'] === 'png'
    && $proofDefaults['success_message_case'] === 'preserve' && $normalizedProofSettings['success_message_case'] === 'preserve'
    && fb_public_message_defaults('en')['proof_download'] === 'Download submission proof',
    'submission proof defaults are disabled, PNG-based, normalized, and publicly labelled');
$relocatedParent = $sandbox . '/relocated'; mkdir($relocatedParent, 0700);
add_filter('fb_files_base_dir', static fn(string $base): string => $relocatedParent . '/form-builder', 50);
$check(fb_prepare_files_base_dir([]) === realpath($relocatedParent) . '/form-builder', 'trusted storage filter provisions a normalized dedicated relocation');

$definitionPath = __DIR__ . '/fixtures/generic.form.json';
$definition = fb_definition_decode((string)file_get_contents($definitionPath));
$fields = $definition['form']['fields'];
$byKey = array_column($fields, null, 'key');
$numericTranslationDefinition = $definition;
foreach ($numericTranslationDefinition['form']['fields'] as &$numericField) if ($numericField['key'] === 'email') $numericField['key'] = '0';
unset($numericField);
$numericTranslationDefinition['form']['settings']['confirmation_email_field'] = '0';
$numericTranslationDefinition['form']['settings']['translations'] = ['fr'=>['form'=>[],'fields'=>[0=>['label'=>'Zero']],'messages'=>[],'email'=>[]]];
$numericTranslationDefinition = fb_definition_decode($numericTranslationDefinition);
$numericTranslationJson = fb_visual_definition_json($numericTranslationDefinition);
$numericTransportJson = fb_json_encode(fb_visual_definition_json_value($numericTranslationDefinition));
$check(str_contains($numericTranslationJson, '"fields":{"0":') && str_contains($numericTransportJson, '"fields":{"0":')
    && fb_definition_decode($numericTranslationJson)['form']['settings']['translations']['fr']['fields'][0]['label'] === 'Zero',
    'numeric translation keys remain object maps across Visual draft storage and transport');
$check(fb_visual_definition_hash($definition) === hash('sha256', fb_json_encode($definition)),
    'Visual canonical hashes retain the legacy representation while draft JSON normalizes map objects');
$check(count(fb_country_catalog()) === 249 && fb_country('ID')['dial'] === '62' && fb_country('ZZ') === null, 'bundled catalog contains the ISO 3166-1 alpha-2 countries and calling metadata');
$check($byKey['phone']['settings']['country_field'] === 'country' && array_keys($definition['form']['settings']['translations']) === ['fr','fr-ca','ja'], 'generic definitions link international phones and accept configurable locales');
$previewDefinition = $definition;
$previewDefinition['form']['css'] = '.draft-unsafe-css{display:none}';
$previewDefinition['form']['js'] = 'window.draftUnsafeScript=true';
$previewDefinition['form']['settings']['unsafe_code_enabled'] = true;
$previewDefinition['form']['fields'][] = ['key'=>'unsafe_block','parent'=>'col_main','type'=>'raw_html','label'=>'Unsafe','placeholder'=>'','help'=>'','required'=>false,'width'=>12,'order'=>40,'hidden'=>false,'options'=>[],'validation'=>[],'settings'=>['html'=>'<script>window.draftRawHtml=true</script>']];
$previewDefinition['form']['fields'][] = ['key'=>'rich_block','parent'=>'col_main','type'=>'richtext','label'=>'Rich','placeholder'=>'','help'=>'','required'=>false,'width'=>12,'order'=>50,'hidden'=>false,'options'=>[],'validation'=>[],'settings'=>['html'=>'<a href="javascript:window.draftRichHtml=true">Unsafe link</a>']];
$previewDefinition['form']['fields'][] = ['key'=>'row_empty','parent'=>null,'type'=>'row','label'=>'','placeholder'=>'','help'=>'','required'=>false,'width'=>12,'order'=>20,'hidden'=>false,'options'=>[],'validation'=>[],'settings'=>[]];
$previewDefinition['form']['fields'][] = ['key'=>'col_empty_a','parent'=>'row_empty','type'=>'col','label'=>'','placeholder'=>'','help'=>'','required'=>false,'width'=>12,'order'=>10,'hidden'=>false,'options'=>[],'validation'=>[],'settings'=>[]];
$previewDefinition['form']['fields'][] = ['key'=>'col_empty_b','parent'=>'row_empty','type'=>'col','label'=>'','placeholder'=>'','help'=>'','required'=>false,'width'=>12,'order'=>20,'hidden'=>false,'options'=>[],'validation'=>[],'settings'=>[]];
$previewHtml = fb_visual_render_preview($previewDefinition);
$check(str_contains($previewHtml, 'data-fbv-draft-preview')
    && str_contains($previewHtml, 'data-fbv-row="row_main"')
    && str_contains($previewHtml, 'data-fbv-col="col_main"')
    && str_contains($previewHtml, 'data-fbv-row="row_empty"')
    && substr_count($previewHtml, 'data-fbv-empty="1"') === 2
    && str_contains($previewHtml, 'fbv-draft-row-marker')
    && str_contains($previewHtml, 'fbv-draft-column-marker')
    && str_contains($previewHtml, 'fbv-draft-empty-column')
    && str_contains($previewHtml, 'data-fbv-structure-action="row"')
    && str_contains($previewHtml, 'data-fbv-structure-action="column"')
    && str_contains($previewHtml, 'data-fbv-structure-action="empty-column"')
    && str_contains($previewHtml, 'data-key="country"')
    && str_contains($previewHtml, 'type="button" class="fb-submit"')
    && !str_contains($previewHtml, 'draft-unsafe-css')
    && !str_contains($previewHtml, 'draftUnsafeScript')
    && !str_contains($previewHtml, 'draftRawHtml')
    && !str_contains($previewHtml, 'draftRichHtml')
    && !str_contains($previewHtml, '/form-submit/'),
    'draft preview exposes safe row, column, and empty-layout markers with public field markup but no executable code or submission controls');
$publicPreviewPdo = new PDO('sqlite::memory:');
$publicPreviewPdo->exec('CREATE TABLE fb_fields (id INTEGER PRIMARY KEY, form_id INTEGER, parent_id INTEGER, type TEXT, label TEXT, field_key TEXT, placeholder TEXT, help_text TEXT, required INTEGER, width INTEGER, sort_order INTEGER, is_hidden INTEGER, options_json TEXT, validation_json TEXT, settings_json TEXT, deleted_at TEXT)');
$insertPublicField = $publicPreviewPdo->prepare('INSERT INTO fb_fields (id,form_id,parent_id,type,label,field_key,required,width,sort_order,is_hidden,deleted_at) VALUES (?,?,?,?,?,?,?,?,?,?,NULL)');
$insertPublicField->execute([1, 91, 0, 'row', '', 'row_public', 0, 12, 10, 0]);
$insertPublicField->execute([2, 91, 1, 'col', '', 'col_public', 0, 12, 10, 0]);
$insertPublicField->execute([3, 91, 2, 'text', 'Public field', 'public_field', 0, 12, 10, 0]);
$publicPreviewHtml = fb_render_form($publicPreviewPdo, ['id'=>91,'slug'=>'public-preview','title'=>'Public preview','description'=>'','settings_json'=>null,'css'=>null,'js'=>null]);
$check(str_contains($publicPreviewHtml, 'data-fb-form="public-preview"')
    && !str_contains($publicPreviewHtml, 'fbv-draft-')
    && !str_contains($publicPreviewHtml, 'data-fbv-'),
    'public rendering excludes every draft-only layout marker');
$checkbox = ['type'=>'checkbox','field_key'=>'consent','label'=>'Consent','required'=>1,'is_hidden'=>0,'options_json'=>fb_json_encode([['value'=>'yes','label'=>'I agree','price'=>0]]),'validation_json'=>null,'settings_json'=>null];
$checkboxHtml = fb_render_field_html($checkbox, 'contract', 'i1', false, fb_default_settings());
$check(str_contains($checkboxHtml, 'name="consent[]"') && str_contains($checkboxHtml, 'required'), 'single-option required checkboxes render without undefined state');
$countryField = ['type'=>'country','field_key'=>'country','label'=>'Country','required'=>1,'is_hidden'=>0,'placeholder'=>'','help_text'=>'','validation_json'=>null,'settings_json'=>null];
$phoneField = ['type'=>'intl_phone','field_key'=>'phone','label'=>'Phone','required'=>1,'is_hidden'=>0,'placeholder'=>'','help_text'=>'','validation_json'=>fb_json_encode(['maxlength'=>25]),'settings_json'=>fb_json_encode(['country_field'=>'country'])];
$countryHtml = fb_render_field_html($countryField, 'contract', 'i1', false, fb_default_settings());
$phoneHtml = fb_render_field_html($phoneField, 'contract', 'i1', false, fb_default_settings());
$check(str_contains($countryHtml, 'data-fb-country') && str_contains($countryHtml, 'value="ID"') && !str_contains($countryHtml, 'Indonesia (+62)')
    && !str_contains($countryHtml, 'type="search"') && !str_contains($countryHtml, 'data-fb-country-search')
    && str_contains($phoneHtml, 'data-country-field="country"'),
    'country picker uses one native type-ahead select and declares its phone dependency');
$parityDefinition = $definition;
$parityDefinition['form']['fields'][4]['validation'] = ['maxlength'=>24,'pattern'=>'^[a-z]+@[a-z]+[.][a-z]+$'];
$parityDefinition['form']['fields'][4]['settings'] = ['align'=>'right','valign'=>'bottom'];
$parityEmail = fb_definition_decode($parityDefinition)['form']['fields'][4];
$parityEmailField = ['type'=>'email','field_key'=>'email','label'=>'Email','required'=>1,'is_hidden'=>0,'placeholder'=>'','help_text'=>'','validation_json'=>fb_json_encode($parityEmail['validation']),'settings_json'=>fb_json_encode($parityEmail['settings'])];
$parityEmailHtml = fb_render_field_html($parityEmailField, 'contract', 'parity', false, fb_default_settings());
[, $parityErrors] = fb_validate_submission([$parityEmailField], ['email'=>'user123@example.test'], [], fb_default_settings());
$check(str_contains($parityEmailHtml, 'class="fb-field fb-al-r fb-v-b"')
    && str_contains($parityEmailHtml, 'maxlength="24"')
    && $parityErrors !== [],
    'Visual parity properties round-trip through definitions, public alignment, and detailed validation');
$imageBlockDefinition = $definition;
$imageBlockDefinition['form']['fields'][] = ['key'=>'hero_image','parent'=>'col_main','type'=>'image_block','label'=>'Hero image','placeholder'=>'','help'=>'','required'=>false,'width'=>12,'order'=>40,'hidden'=>false,'options'=>[],'validation'=>[],'settings'=>['url'=>'/static/img/hero.jpg','alt'=>'Campus courtyard','caption'=>'Welcome to campus','width'=>'50']];
$decodedImageBlock = fb_definition_decode($imageBlockDefinition)['form']['fields'][5];
$imageBlockField = ['type'=>'image_block','field_key'=>'hero_image','label'=>'Hero image','required'=>0,'is_hidden'=>0,'validation_json'=>null,'settings_json'=>fb_json_encode($decodedImageBlock['settings'])];
$imageBlockHtml = fb_render_field_html($imageBlockField, 'contract', 'image-block', false, fb_default_settings());
$check(str_contains($imageBlockHtml, 'src="/static/img/hero.jpg"')
    && str_contains($imageBlockHtml, 'alt="Campus courtyard"')
    && str_contains($imageBlockHtml, '<figcaption>Welcome to campus</figcaption>')
    && str_contains($imageBlockHtml, 'style="max-width:50%"'),
    'Image Block metadata round-trips through definitions and the public renderer');
$invalidImageBlock = $imageBlockDefinition;
$invalidImageBlock['form']['fields'][5]['settings']['url'] = 'javascript:alert(1)';
$check($rejects(static fn() => fb_definition_decode($invalidImageBlock)), 'deep validation rejects unsafe Image Block URLs');
$protectedContentDefinition = $definition;
$protectedContentDefinition['form']['settings']['unsafe_code_enabled'] = true;
$protectedContentDefinition['form']['fields'][] = ['key'=>'rich_content','parent'=>'col_main','type'=>'richtext','label'=>'Rich content','placeholder'=>'','help'=>'','required'=>false,'width'=>12,'order'=>40,'hidden'=>false,'options'=>[],'validation'=>[],'settings'=>['html'=>'<p>Rich <strong>content</strong>.</p>']];
$protectedContentDefinition['form']['fields'][] = ['key'=>'raw_content','parent'=>'col_main','type'=>'raw_html','label'=>'Raw content','placeholder'=>'','help'=>'','required'=>false,'width'=>12,'order'=>50,'hidden'=>false,'options'=>[],'validation'=>[],'settings'=>['html'=>'<section data-contract="raw">Raw content</section>']];
$decodedProtectedContent = fb_definition_decode($protectedContentDefinition);
$richContentField = ['type'=>'richtext','field_key'=>'rich_content','label'=>'Rich content','required'=>0,'is_hidden'=>0,'settings_json'=>fb_json_encode($decodedProtectedContent['form']['fields'][5]['settings'])];
$rawContentField = ['type'=>'raw_html','field_key'=>'raw_content','label'=>'Raw content','required'=>0,'is_hidden'=>0,'settings_json'=>fb_json_encode($decodedProtectedContent['form']['fields'][6]['settings'])];
$richContentHtml = fb_render_field_html($richContentField, 'contract', 'rich-content', true, fb_default_settings());
$rawContentHtml = fb_render_field_html($rawContentField, 'contract', 'raw-content', true, fb_default_settings());
$check(str_contains($richContentHtml, '<p>Rich <strong>content</strong>.</p>')
    && str_contains($rawContentHtml, '<section data-contract="raw">Raw content</section>')
    && fb_visual_definition_has_unsafe_code($decodedProtectedContent)
    && !array_key_exists('html', fb_visual_safe_definition($decodedProtectedContent)['form']['fields'][5]['settings']),
    'protected Rich Text and Raw HTML round-trip for authorized rendering while redacted Visual definitions omit source');
$GLOBALS['__APP_LOCALE'] = 'fr-CA';
$localizedSettings = array_merge(fb_default_settings(), $definition['form']['settings']);
$localizedPhone = fb_localized_field(['field_key'=>'phone','label'=>'Phone'], $localizedSettings);
$check(fb_locale() === 'fr-ca' && fb_localized_form(['title'=>'Contact'], $localizedSettings)[0]['title'] === 'Formulaire de contact' && $localizedPhone['label'] === 'Telephone', 'exact locale overlays inherit partial base-language translations');

[$normalizedContact, $contactErrors] = fb_validate_submission([$countryField,$phoneField], ['country'=>'id','phone'=>'0812 3456 7890'], [], fb_default_settings());
$check($contactErrors === [] && $normalizedContact === ['country'=>'ID','phone'=>'+6281234567890'], 'country and local phone values normalize to ISO alpha-2 and E.164');
$check(fb_normalize_international_phone('02 9374 4000', 'AU') === '+61293744000' && fb_normalize_international_phone('+6721234567', 'AQ') === '+6721234567', 'normalization supports landlines and explicit E.164 numbers for countries without a unique calling code');
[, $contactErrors] = fb_validate_submission([$countryField,$phoneField], ['country'=>'ID','phone'=>'+49 30 123456'], [], fb_default_settings());
$check($contactErrors !== [], 'international phone validation rejects a calling code that conflicts with the linked country');

$invalid = $definition; $invalid['form']['fields'][3]['validation']['unknown_rule'] = true;
$check($rejects(static fn() => fb_definition_decode($invalid)), 'deep validation rejects unknown nested keys');
$selectDefinition = $definition;
$selectDefinition['form']['fields'][] = ['key'=>'choice','parent'=>'col_main','type'=>'select','label'=>'Choice','placeholder'=>'','help'=>'','required'=>false,'width'=>12,'order'=>40,'hidden'=>false,'options'=>[['value'=>'one','label'=>'One','price'=>0,'capacity'=>3]],'validation'=>[],'settings'=>[]];
$selectDefinition['form']['settings']['success_message'] = 'Registered for {value} ({label})';
$selectDefinition['form']['settings']['success_message_case'] = 'upper';
$selectDefinition['form']['settings']['success_detail_field'] = 'choice';
$selectDefinition['form']['settings']['submission_proof_enabled'] = '1';
$selectDefinition['form']['settings']['submission_proof_format'] = 'pdf';
$selectDefinition['form']['settings']['translations']['fr-ca']['form']['success_message'] = 'Inscrit a {value}';
$decodedCapacity = fb_definition_decode($selectDefinition);
$capacityField = ['type'=>'select','field_key'=>'choice','label'=>'Choice','required'=>1,'is_hidden'=>0,'placeholder'=>'','help_text'=>'','options_json'=>fb_json_encode($decodedCapacity['form']['fields'][5]['options']),'validation_json'=>null,'settings_json'=>null];
$capacityOptions = fb_field_options($capacityField);
$fullOptionHtml = fb_render_field_html($capacityField, 'contract', 'i1', false, fb_default_settings(), ['choice'=>['one'=>3]]);
$availableOptionHtml = fb_render_field_html($capacityField, 'contract', 'i2', false, fb_default_settings(), ['choice'=>['one'=>2]]);
$check(($capacityOptions[0]['capacity'] ?? null) === 3
    && str_contains($fullOptionHtml, 'value="one" disabled aria-disabled="true"')
    && str_contains($fullOptionHtml, 'One — Full')
    && !str_contains($availableOptionHtml, 'value="one" disabled'),
    'select capacity round-trips through definitions and disables only a full public option');
$localizedSuccessSettings = array_merge(fb_default_settings(), $decodedCapacity['form']['settings']);
[, $localizedSuccessSettings] = fb_localized_form(['title'=>'Contact'], $localizedSuccessSettings);
$successValue = fb_success_value_text($capacityField, 'one');
$successNotification = fb_success_notification_text(fb_success_notification_template($localizedSuccessSettings), 'Choice', $successValue, $localizedSuccessSettings['success_message_case']);
$legacySuccessTemplate = fb_success_notification_template(array_merge(fb_default_settings(), ['success_message'=>'Current message','success_detail_template'=>'Legacy {value}']));
$check($decodedCapacity['form']['settings']['success_detail_field'] === 'choice'
    && $decodedCapacity['form']['settings']['submission_proof_enabled'] === '1'
    && $decodedCapacity['form']['settings']['submission_proof_format'] === 'pdf'
    && $localizedSuccessSettings['success_message'] === 'Inscrit a {value}'
    && $successValue === 'One'
    && $successNotification === 'INSCRIT A ONE'
    && $legacySuccessTemplate === 'Legacy {value}',
    'one localized success template and letter case drive notification and proof with legacy template fallback');
$invalid = $selectDefinition; $invalid['form']['settings']['success_detail_field'] = 'missing';
$check($rejects(static fn() => fb_definition_decode($invalid)), 'deep validation rejects unknown success detail references');
$invalid = $selectDefinition; $invalid['form']['fields'][5]['hidden'] = true;
$check($rejects(static fn() => fb_definition_decode($invalid)), 'deep validation rejects hidden success detail references');
$invalid = $selectDefinition; $invalid['form']['settings']['submission_proof_enabled'] = 'yes';
$check($rejects(static fn() => fb_definition_decode($invalid)), 'deep validation rejects malformed submission proof toggles');
$invalid = $selectDefinition; $invalid['form']['settings']['submission_proof_format'] = 'docx';
$check($rejects(static fn() => fb_definition_decode($invalid)), 'deep validation rejects unsupported submission proof formats');
$invalid = $selectDefinition; $invalid['form']['settings']['success_message_case'] = 'title';
$check($rejects(static fn() => fb_definition_decode($invalid)), 'deep validation rejects unsupported success message letter case');
$displayLabel = 'Kebidanan : "Midwife Challenge" | Sesi A';
$labelDefinition = $selectDefinition;
$labelDefinition['form']['fields'][5]['options'][0]['label'] = $displayLabel;
$decodedLabel = fb_definition_decode($labelDefinition);
$labelField = $capacityField;
$labelField['options_json'] = fb_json_encode($decodedLabel['form']['fields'][5]['options']);
$check(($decodedLabel['form']['fields'][5]['options'][0]['label'] ?? null) === $displayLabel
    && str_contains(fb_render_field_html($labelField, 'contract', 'i3', false, fb_default_settings()), 'Kebidanan : &quot;Midwife Challenge&quot; | Sesi A'),
    'select labels preserve punctuation, quotes, and literal pipe characters');
$parsedCapacity = fb_parse_option_lines("biomedis|Dart Mutation|0|16\nunlimited|Other|0|", 'select');
$longOptionValue = str_repeat('a', 120);
$longParsed = fb_parse_option_lines($longOptionValue . '|Long value|0|16', 'select');
$check(($parsedCapacity[0]['capacity'] ?? null) === 16 && !array_key_exists('capacity', $parsedCapacity[1])
    && ($longParsed[0]['value'] ?? '') === $longOptionValue,
    'Builder option syntax preserves optional select capacity and existing 200-character value compatibility');
$invalid = $selectDefinition; $invalid['form']['fields'][5]['options'][0]['price'] = 'free';
$check($rejects(static fn() => fb_definition_decode($invalid)), 'deep validation rejects malformed option prices');
$invalid = $selectDefinition; $invalid['form']['fields'][5]['options'][0]['capacity'] = 0;
$check($rejects(static fn() => fb_definition_decode($invalid)), 'deep validation rejects zero select capacity');
$invalid = $selectDefinition; $invalid['form']['fields'][5]['type'] = 'radio';
$check($rejects(static fn() => fb_definition_decode($invalid)), 'deep validation rejects capacity on non-select options');
$invalid = $definition; $invalid['form']['fields'][3]['parent'] = 'row_main';
$check($rejects(static fn() => fb_definition_decode($invalid)), 'deep validation rejects non-container parent relationships');
$invalid = $definition; $invalid['form']['fields'][] = ['key'=>'date','parent'=>'col_main','type'=>'date','label'=>'Date','placeholder'=>'','help'=>'','required'=>false,'width'=>12,'order'=>40,'hidden'=>false,'options'=>[],'validation'=>['before_field'=>'email'],'settings'=>[]];
$check($rejects(static fn() => fb_definition_decode($invalid)), 'deep validation rejects invalid date references');
$invalid = $definition; $invalid['form']['fields'][3]['settings']['country_field'] = 'email';
$check($rejects(static fn() => fb_definition_decode($invalid)), 'deep validation rejects invalid country field references');
$invalid = $definition; $invalid['form']['settings']['confirmation_email_field'] = 'phone';
$check($rejects(static fn() => fb_definition_decode($invalid)), 'deep validation rejects non-email mail references');
$invalid = $selectDefinition; $invalid['form']['settings']['translations']['fr']['fields']['choice']['options']['unknown'] = 'Inconnu';
$check($rejects(static fn() => fb_definition_decode($invalid)), 'deep validation rejects unknown translated options');
$invalid = $definition; $invalid['form']['fields'][] = ['key'=>'attachment','parent'=>'col_main','type'=>'file','label'=>'Attachment','placeholder'=>'','help'=>'','required'=>false,'width'=>12,'order'=>40,'hidden'=>false,'options'=>[],'validation'=>['max_bytes'=>1024,'exts'=>['exe']],'settings'=>[]];
$check($rejects(static fn() => fb_definition_decode($invalid)), 'deep validation rejects unsafe upload extensions');
$uploadDefinition = $definition;
$uploadDefinition['form']['fields'][] = ['key'=>'attachment','parent'=>'col_main','type'=>'file','label'=>'Attachment','placeholder'=>'','help'=>'','required'=>false,'width'=>12,'order'=>40,'hidden'=>false,'options'=>[],'validation'=>['max_bytes'=>5242880,'max_files'=>3,'exts'=>['pdf','jpg']],'settings'=>['upload_description_html'=>'<p>Attach <strong>records</strong>.</p><script>unsafe()</script><a href="javascript:unsafe()">bad</a>','preview_mode'=>'real']];
$decodedUpload = fb_definition_decode($uploadDefinition);
$decodedUploadField = $decodedUpload['form']['fields'][5];
$uploadDbField = ['type'=>'file','field_key'=>'attachment','label'=>'Attachment','required'=>0,'is_hidden'=>0,'help_text'=>'Additional help below upload.','validation_json'=>fb_json_encode($decodedUploadField['validation']),'settings_json'=>fb_json_encode($decodedUploadField['settings'])];
$uploadHtml = fb_render_field_html($uploadDbField, 'contract', 'i4', false, fb_default_settings());
$legacyUploadField = $uploadDbField;
$legacyUploadField['help_text'] = 'Legacy help below upload.';
$legacyUploadField['settings_json'] = fb_json_encode(['preview_mode'=>'icon']);
$legacyUploadHtml = fb_render_field_html($legacyUploadField, 'contract', 'i5', false, fb_default_settings());
$sanitizedUploadDescription = fb_sanitize_upload_description('<?xml encoding="utf-8" ?><p>Stable <strong>description</strong>.</p>');
$normalizedUploads = fb_normalize_uploaded_files(['name'=>['one.pdf','two.jpg'],'type'=>['application/pdf','image/jpeg'],'tmp_name'=>['/tmp/one','/tmp/two'],'error'=>[UPLOAD_ERR_OK,UPLOAD_ERR_OK],'size'=>[100,200]]);
$check($decodedUploadField['validation']['max_files'] === 3
    && $decodedUploadField['settings']['preview_mode'] === 'real'
    && !str_contains($decodedUploadField['settings']['upload_description_html'], '<script')
    && !str_contains($decodedUploadField['settings']['upload_description_html'], 'javascript:')
    && str_contains($uploadHtml, 'class="fb-upload-description"')
    && str_contains($uploadHtml, 'Attach <strong>records</strong>.')
    && strpos($uploadHtml, 'fb-label') < strpos($uploadHtml, 'fb-upload-description')
    && strpos($uploadHtml, 'fb-upload-description') < strpos($uploadHtml, 'fb-drop')
    && strpos($uploadHtml, 'fb-drop') < strpos($uploadHtml, 'class="fb-help"')
    && str_contains($uploadHtml, 'Additional help below upload.')
    && str_contains($uploadHtml, 'name="attachment[]"')
    && str_contains($uploadHtml, 'data-max-files="3"')
    && str_contains($uploadHtml, 'name="fb_upload_count[attachment]"')
    && str_contains($uploadHtml, 'data-preview-mode="real"')
    && str_contains($uploadHtml, 'data-fb-upload-error')
    && count($normalizedUploads) === 2
    && $normalizedUploads[1]['name'] === 'two.jpg',
    'upload definitions sanitize descriptions and render additive removable multi-file controls');
$check(!str_contains($legacyUploadHtml, 'fb-upload-description')
    && strpos($legacyUploadHtml, 'fb-drop') < strpos($legacyUploadHtml, 'class="fb-help"')
    && substr_count($legacyUploadHtml, 'Legacy help below upload.') === 1,
    'upload help remains independent below the upload control when no description exists');
$check($sanitizedUploadDescription === fb_sanitize_upload_description($sanitizedUploadDescription)
    && !str_contains($sanitizedUploadDescription, '<?xml')
    && str_contains($sanitizedUploadDescription, '<strong>description</strong>'),
    'upload description sanitization is idempotent and removes sanitizer transport declarations');
$publicRenderer = (string)file_get_contents(dirname(__DIR__) . '/public/render.php');
$check(str_contains($publicRenderer, "var selectedFiles = []")
    && str_contains($publicRenderer, 'selectedFiles.slice()')
    && str_contains($publicRenderer, 'transfer.items.add(file)')
    && str_contains($publicRenderer, "remove.setAttribute('data-fb-remove-file', '')")
    && str_contains($publicRenderer, 'selectedIndex !== index')
    && str_contains($publicRenderer, "restoreFiles(message(I18N.too_many_files")
    && str_contains($publicRenderer, "assignFiles(selectedFiles)"),
    'public upload controls append sequential choices, remove individual files, and preserve valid selections after errors');
$invalid = $uploadDefinition; $invalid['form']['fields'][5]['validation']['max_files'] = FB_UPLOAD_MAX_FILES + 1;
$check($rejects(static fn() => fb_definition_decode($invalid)), 'deep validation rejects excessive upload counts');
$invalid = $uploadDefinition; $invalid['form']['fields'][5]['settings']['preview_mode'] = 'embed';
$check($rejects(static fn() => fb_definition_decode($invalid)), 'deep validation rejects unsupported upload preview modes');
$check(fb_normalize_stored_attachments(['original'=>'legacy.pdf']) === [['original'=>'legacy.pdf']]
    && fb_normalize_stored_attachments([['original'=>'one.pdf'],['original'=>'two.pdf']])[1]['original'] === 'two.pdf',
    'stored attachment normalization supports legacy objects and multi-file lists');
$countMismatchPost = ['fb_upload_count'=>['attachment'=>'2']];
[, $countMismatchErrors] = fb_validate_submission([$uploadDbField], $countMismatchPost, [], fb_default_settings());
$check($countMismatchErrors !== [] && str_contains(implode(' ', $countMismatchErrors), 'truncated'), 'declared browser upload counts detect server-side truncation');
$invalid = $definition; $invalid['form']['settings']['translations']['not_a_locale'] = [];
$check($rejects(static fn() => fb_definition_decode($invalid)), 'deep validation rejects malformed locale identifiers');
$check($rejects(static fn() => fb_definition_decode(str_repeat('x', FB_DEFINITION_MAX_BYTES + 1))), 'definition input is bounded');

$dateField = static fn(string $key, string $label, array $validation = []): array => ['type'=>'date','field_key'=>$key,'label'=>$label,'required'=>1,'is_hidden'=>0,'validation_json'=>fb_json_encode($validation)];
$settings = fb_default_settings();
[$valid, $errors] = fb_validate_submission([$dateField('start','Start',['before_field'=>'end']),$dateField('end','End',['after_field'=>'start'])], ['start'=>'2027-01-01','end'=>'2027-02-01'], [], $settings);
$check($errors === [] && $valid['start'] === '2027-01-01', 'strict valid date range passes');
[, $errors] = fb_validate_submission([$dateField('event','Event',['min'=>'2027-01-01','max'=>'2027-12-31'])], ['event'=>'2026-12-31'], [], $settings);
$check(count($errors) === 1 && str_contains($errors[0], 'on or after 2027-01-01'), 'server-side date validation enforces configured absolute bounds');
[, $errors] = fb_validate_submission([$dateField('start','Start',['before_field'=>'end']),$dateField('end','End',['after_field'=>'start'])], ['start'=>'2027-02-30','end'=>'2027-01-01'], [], $settings);
$check(count($errors) >= 2, 'invalid calendar and cross-field date ranges fail');
$check(fb_csv_cell(' =cmd') === "' =cmd" && fb_csv_cell("\t@cmd") === "'\t@cmd" && fb_csv_cell('ordinary') === 'ordinary', 'CSV formulas including leading whitespace are neutralized');
$check(fb_format_currency(1250, 'EUR') === 'EUR 1,250' && fb_format_currency(1250, 'bad') === 'USD 1,250', 'priced options use a validated configurable currency code');
$exportFields = [
    ['field_key'=>'name','type'=>'text','label'=>'Name','is_hidden'=>0],
    ['field_key'=>'country','type'=>'country','label'=>'Country','is_hidden'=>0],
    ['field_key'=>'choice','type'=>'select','label'=>'Workshop','is_hidden'=>0,'options_json'=>fb_json_encode([['value'=>'session_a','label'=>'Session A','price'=>0]])],
    ['field_key'=>'attachment','type'=>'file','label'=>'Attachment','is_hidden'=>0,'validation_json'=>fb_json_encode(['max_files'=>2])],
    ['field_key'=>'private','type'=>'text','label'=>'Private','is_hidden'=>1],
];
$exportSettings = fb_default_settings(); $exportSettings['show_total'] = '1';
$exportColumns = fb_submission_export_columns($exportFields, fb_field_types(), $exportSettings);
$exportRecord = fb_submission_export_record([
    'id'=>17,'form_id'=>3,
    'reference_code'=>'FB-1','workflow_status'=>'submitted','created_at'=>'2026-09-16 10:00:00','updated_at'=>'2026-09-16 10:01:00','ip'=>'203.0.113.1',
    'data_json'=>fb_json_encode(['name'=>'=unsafe','country'=>'ID','choice'=>'session_a','private'=>'hidden']),
    'files_json'=>fb_json_encode(['attachment'=>[['original'=>'document.pdf'],['original'=>'photo.jpg']]]),
    'totals_json'=>fb_json_encode(['total'=>1250]),
], $exportColumns, 'https://example.test/dashboard/');
$check(array_column($exportColumns, 'label') === ['Reference','Workflow','Submitted','Updated','IP Address','Name','Country','Workshop','Attachment (file 1)','Attachment (file 2)','Total']
    && $exportRecord['field:country'] === 'Indonesia (ID)' && $exportRecord['field:choice'] === 'Session A'
    && $exportRecord['field:attachment'] === 'document.pdf' && $exportRecord['field:attachment:2'] === 'photo.jpg'
    && $exportRecord['field:attachment:url'] === 'https://example.test/dashboard/?page=admin%2Ftools%2Fform-builder&view=submissions&id=3&action=file&sid=17&fkey=attachment&file=0'
    && str_ends_with($exportRecord['field:attachment:2:url'], '&file=1')
    && !isset($exportRecord['field:private']) && $exportRecord['total'] === 1250,
    'submission export maps choice labels and emits one protected attachment link per configured file slot');
$check(fb_submission_csv_cell(" \t=SUM(1,1)\nnext") === "' \t=SUM(1,1) next" && fb_submission_csv_cell('ordinary') === 'ordinary', 'submission CSV neutralizes formulas and line breaks');
$csvStream = fopen('php://temp', 'w+b');
$csvCells = ['plain', 'a\\"b', fb_submission_csv_cell(' =SUM(1,1)')];
fputcsv($csvStream, $csvCells, ';', '"', ''); rewind($csvStream);
$csvRoundTrip = fgetcsv($csvStream, null, ';', '"', ''); fclose($csvStream);
$check($csvRoundTrip === $csvCells, 'Excel-friendly CSV preserves quotes and backslashes with standards-compliant escaping');
$xlsxSupport = fb_submission_export_support();
if ($xlsxSupport['available']) require_once $xlsxSupport['autoload'];
$check($xlsxSupport['available'] && class_exists(\PhpOffice\PhpSpreadsheet\Spreadsheet::class), 'bundled PhpSpreadsheet runtime is available for Excel exports');
$xlsxPath = sys_get_temp_dir() . '/fb-xlsx-contract-' . getmypid() . '.xlsx';
$workbook = new \PhpOffice\PhpSpreadsheet\Spreadsheet();
$worksheet = $workbook->getActiveSheet();
$worksheet->setCellValueExplicit('A1', 'Reference', \PhpOffice\PhpSpreadsheet\Cell\DataType::TYPE_STRING);
$worksheet->setCellValueExplicit('A2', '=unsafe', \PhpOffice\PhpSpreadsheet\Cell\DataType::TYPE_STRING);
$worksheet->setCellValue('B2', \PhpOffice\PhpSpreadsheet\Shared\Date::PHPToExcel(strtotime('2026-09-16 10:00:00')));
$worksheet->freezePane('A2');
$xlsxWriter = new \PhpOffice\PhpSpreadsheet\Writer\Xlsx($workbook); $xlsxWriter->save($xlsxPath); $workbook->disconnectWorksheets();
$loadedWorkbook = \PhpOffice\PhpSpreadsheet\IOFactory::load($xlsxPath); $loadedSheet = $loadedWorkbook->getActiveSheet();
$check($loadedSheet->getCell('A2')->getValue() === '=unsafe'
    && $loadedSheet->getCell('A2')->getDataType() === \PhpOffice\PhpSpreadsheet\Cell\DataType::TYPE_STRING
    && is_numeric($loadedSheet->getCell('B2')->getValue()),
    'generated XLSX reopens with formula-like text inert and dates stored numerically');
$loadedWorkbook->disconnectWorksheets(); unlink($xlsxPath);

$dbFields = [];
foreach ($fields as $field) $dbFields[] = ['field_key'=>$field['key'],'type'=>$field['type'],'label'=>$field['label'],'is_hidden'=>0,'options_json'=>fb_json_encode($field['options'] ?? []),'validation_json'=>fb_json_encode($field['validation'] ?? []),'settings_json'=>fb_json_encode($field['settings'] ?? [])];
$form = ['id'=>1,'slug'=>'contact','deleted_at'=>null,'settings_json'=>fb_json_encode(array_merge(fb_default_settings(), $definition['form']['settings']))];
$record = ['schema'=>1,'reference_code'=>'LEGACY-001','workflow_status'=>'reviewing','created_at'=>'2025-01-02 03:04:05','updated_at'=>'2025-01-03 04:05:06','notes'=>[['at'=>'2025-01-03 04:05:06','actor'=>null,'text'=>'Reviewed during migration.']],'history'=>[['at'=>'2025-01-02 03:04:05','actor'=>null,'from'=>null,'to'=>'submitted','source'=>'legacy']],'source'=>['system'=>'legacy-app','record'=>101],'data'=>['country'=>'ID','phone'=>'+6281234567890','email'=>'person@example.test'],'files'=>[],'totals'=>[],'ip'=>null,'is_read'=>true,'is_deleted'=>false];
$normalized = fb_normalize_legacy_submission($record, $form, $dbFields, false);
$check($normalized['reference_code'] === 'LEGACY-001' && $normalized['created_at'] === $record['created_at'] && $normalized['notes'] === $record['notes'] && $normalized['source'] === $record['source'], 'generic legacy import contract preserves reference, timestamps, notes, and provenance');
$multiImportRecord = $record;
$multiImportRecord['files'] = ['attachment'=>[
    ['stored'=>'1/2026/10/one.pdf','original'=>'one.pdf','mime'=>'application/pdf','size'=>100,'sha256'=>str_repeat('a', 64)],
    ['stored'=>'1/2026/10/two.jpg','original'=>'two.jpg','mime'=>'image/jpeg','size'=>200,'sha256'=>str_repeat('b', 64)],
]];
$multiImported = fb_normalize_legacy_submission($multiImportRecord, $form, [...$dbFields, $uploadDbField], false);
$check(count($multiImported['files']['attachment']) === 2
    && $multiImported['files']['attachment'][1]['original'] === 'two.jpg',
    'legacy import validates and preserves multi-file attachment lists');
$excessImport = $multiImportRecord;
$excessImport['files']['attachment'][] = ['stored'=>'1/2026/10/three.pdf','original'=>'three.pdf','mime'=>'application/pdf','size'=>300,'sha256'=>str_repeat('c', 64)];
$excessImport['files']['attachment'][] = ['stored'=>'1/2026/10/four.pdf','original'=>'four.pdf','mime'=>'application/pdf','size'=>400,'sha256'=>str_repeat('d', 64)];
$check($rejects(static fn() => fb_normalize_legacy_submission($excessImport, $form, [...$dbFields, $uploadDbField], false)), 'legacy import rejects attachment lists above the field limit');
$divergent = $record; $divergent['data']['email'] = 'changed@example.test';
$check(hash('sha256', fb_json_encode(fb_import_canonicalize($normalized))) !== hash('sha256', fb_json_encode(fb_import_canonicalize(fb_normalize_legacy_submission($divergent, $form, $dbFields, false)))), 'generic import payload hashing detects divergent repeats');

$remove = static function (string $path) use (&$remove): void { if (is_dir($path) && !is_link($path)) { foreach (new FilesystemIterator($path) as $entry) $remove($entry->getPathname()); rmdir($path); } else unlink($path); };
$remove($sandbox);
if ($failures) { fwrite(STDERR, 'Behavior contract failed: ' . implode('; ', $failures) . "\n"); exit(1); }
echo "RESULT: ALL PASS\n";
