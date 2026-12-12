<?php
// /plugins/form-builder/admin/ajax.php — builder AJAX endpoint (/fb-builder/)
declare(strict_types=1);

$publicRoot = realpath(__DIR__ . '/../../..') ?: dirname(__DIR__, 3);
require_once $publicRoot . '/app/bootstrap_core.php';
require_once __DIR__ . '/_canvas.php';

function fb_json(array $data, int $code = 200): void {
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($data, JSON_UNESCAPED_UNICODE);
    exit;
}

if (!($pdo instanceof PDO)) fb_json(['ok' => false, 'error' => 'DB unavailable'], 500);
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') fb_json(['ok' => false, 'error' => 'POST required'], 405);

$uid = function_exists('current_user_id') ? current_user_id() : 0;
if ($uid <= 0) fb_json(['ok' => false, 'error' => 'Login required'], 401);
if (!function_exists('user_can') || !user_can($pdo, $uid, 'plugin.form-builder.workspace.access')) fb_json(['ok' => false, 'error' => 'Access denied'], 403);
if (!function_exists('csrf_check') || !csrf_check((string)($_POST['csrf_token'] ?? ''))) fb_json(['ok' => false, 'error' => 'Invalid CSRF'], 403);

fb_assert_schema($pdo);
$formId = (int)($_POST['form_id'] ?? 0);
$form = $formId > 0 ? fb_get_form($pdo, $formId) : null;
if ($form === null || ($form['deleted_at'] ?? null) !== null) fb_json(['ok' => false, 'error' => 'Form not found'], 404);
if (!fb_can_access_form($pdo, $form, $uid)) fb_json(['ok' => false, 'error' => 'Access denied'], 403);

$action = (string)($_POST['fb_action'] ?? '');
$types = fb_field_types();
$canUnsafeCode = user_can($pdo, $uid, 'plugin.form-builder.unsafe-code.manage');

$touch = static function () use ($pdo, $formId): void {
    $pdo->prepare('UPDATE `fb_forms` SET updated_at = NOW() WHERE id = ?')->execute([$formId]);
};

$renumber = static function (int $parent) use ($pdo, $formId): void {
    $st = $pdo->prepare('SELECT id FROM `fb_fields` WHERE form_id = ? AND parent_id = ? ORDER BY sort_order, id');
    $st->execute([$formId, $parent]);
    $ids = $st->fetchAll(PDO::FETCH_COLUMN) ?: [];
    $u = $pdo->prepare('UPDATE `fb_fields` SET sort_order = ? WHERE id = ?');
    foreach ($ids as $i => $id) $u->execute([($i + 1) * 10, (int)$id]);
};

$node = static function (int $id) use ($pdo, $formId): ?array {
    $st = $pdo->prepare('SELECT * FROM `fb_fields` WHERE id = ? AND form_id = ? LIMIT 1');
    $st->execute([$id, $formId]);
    $r = $st->fetch(PDO::FETCH_ASSOC);
    return is_array($r) ? $r : null;
};

try {
    if (in_array($action, ['add_row', 'set_cols', 'add_field', 'move', 'delete', 'save_field'], true)) {
        $mutationLock = fb_acquire_form_mutation_lock($pdo, $formId);
        register_shutdown_function(static function () use ($pdo, $mutationLock): void { fb_release_form_mutation_lock($pdo, $mutationLock); });
        $form = fb_get_form($pdo, $formId);
        if ($form === null || ($form['deleted_at'] ?? null) !== null) fb_json(['ok' => false, 'error' => 'Form not found'], 404);
        if (!fb_can_access_form($pdo, $form, $uid)) fb_json(['ok' => false, 'error' => 'Access denied'], 403);
    }
    switch ($action) {
        case 'canvas':
            fb_json(['ok' => true, 'html' => fb_render_canvas($form, fb_get_tree($pdo, $formId))]);

        case 'add_row': {
            $cols = max(1, min(4, (int)($_POST['cols'] ?? 2)));
            $maxSort = (int)$pdo->query("SELECT COALESCE(MAX(sort_order), 0) FROM `fb_fields` WHERE form_id = {$formId} AND parent_id = 0")->fetchColumn();
            $pdo->prepare("INSERT INTO `fb_fields` (form_id, type, label, field_key, parent_id, sort_order) VALUES (?, 'row', '', ?, 0, ?)")
                ->execute([$formId, 'row_' . bin2hex(random_bytes(4)), $maxSort + 10]);
            $rowId = (int)$pdo->lastInsertId();
            for ($c = 1; $c <= $cols; $c++) {
                $pdo->prepare("INSERT INTO `fb_fields` (form_id, type, label, field_key, parent_id, sort_order) VALUES (?, 'col', '', ?, ?, ?)")
                    ->execute([$formId, 'col_' . bin2hex(random_bytes(4)), $rowId, $c * 10]);
            }
            $touch();
            fb_json(['ok' => true, 'html' => fb_render_canvas($form, fb_get_tree($pdo, $formId))]);
        }

        case 'set_cols': {
            $rowId = (int)($_POST['row_id'] ?? 0);
            $want = max(1, min(4, (int)($_POST['cols'] ?? 1)));
            $row = $node($rowId);
            if ($row === null || $row['type'] !== 'row') fb_json(['ok' => false, 'error' => 'Row not found'], 404);
            $st = $pdo->prepare("SELECT * FROM `fb_fields` WHERE form_id = ? AND parent_id = ? AND type = 'col' ORDER BY sort_order, id");
            $st->execute([$formId, $rowId]);
            $cols = $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
            $have = count($cols);
            if ($want > $have) {
                $maxSort = $have ? (int)end($cols)['sort_order'] : 0;
                for ($c = $have + 1; $c <= $want; $c++) {
                    $pdo->prepare("INSERT INTO `fb_fields` (form_id, type, label, field_key, parent_id, sort_order) VALUES (?, 'col', '', ?, ?, ?)")
                        ->execute([$formId, 'col_' . bin2hex(random_bytes(4)), $rowId, $maxSort + ($c - $have) * 10]);
                }
            } elseif ($want < $have && $have > 0) {
                $keep = array_slice($cols, 0, $want);
                $drop = array_slice($cols, $want);
                $firstId = (int)$keep[0]['id'];
                $maxInFirst = (int)$pdo->query("SELECT COALESCE(MAX(sort_order), 0) FROM `fb_fields` WHERE form_id = {$formId} AND parent_id = {$firstId}")->fetchColumn();
                foreach ($drop as $d) {
                    // move fields of dropped columns into the first kept column
                    $pdo->prepare('UPDATE `fb_fields` SET parent_id = ?, sort_order = sort_order + ? WHERE parent_id = ?')
                        ->execute([$firstId, $maxInFirst + 100, (int)$d['id']]);
                    $pdo->prepare('DELETE FROM `fb_fields` WHERE id = ?')->execute([(int)$d['id']]);
                }
                $renumber($firstId);
            }
            $touch();
            fb_json(['ok' => true, 'html' => fb_render_canvas($form, fb_get_tree($pdo, $formId))]);
        }

        case 'add_field': {
            $type = (string)($_POST['type'] ?? '');
            if (!isset($types[$type]) || !empty($types[$type]['container'])) fb_json(['ok' => false, 'error' => 'Invalid type'], 422);
            if (in_array($type, ['richtext', 'raw_html'], true) && !$canUnsafeCode) fb_json(['ok' => false, 'error' => 'Unsafe-code permission required'], 403);
            $countryKey = null;
            if ($type === 'intl_phone') {
                $country = $pdo->prepare("SELECT field_key FROM fb_fields WHERE form_id = ? AND type = 'country' AND is_hidden = 0 AND deleted_at IS NULL ORDER BY sort_order,id LIMIT 1");
                $country->execute([$formId]);
                $countryKey = $country->fetchColumn();
                if (!is_string($countryKey) || $countryKey === '') fb_json(['ok'=>false,'error'=>'Add a visible country field before adding an international phone'], 422);
            }
            $colId = (int)($_POST['col_id'] ?? 0);
            $col = $node($colId);
            if ($col === null || $col['type'] !== 'col') fb_json(['ok' => false, 'error' => 'Column not found'], 404);
            $index = max(0, (int)($_POST['index'] ?? 999));
            $base = fb_normalize_key($types[$type]['label']);
            $key = $base; $i = 2;
            fb_assert_submission_history_field_json($pdo, $formId);
            $st = $pdo->prepare('SELECT COUNT(*) FROM `fb_fields` WHERE form_id = ? AND field_key = ?');
            while (true) {
                $st->execute([$formId, $key]);
                if ((int)$st->fetchColumn() === 0 && !fb_submission_history_uses_field_keys($pdo, $formId, [$key])) break;
                $key = $base . '_' . $i++;
            }
            $maxSort = (int)$pdo->query("SELECT COALESCE(MAX(sort_order), 0) FROM `fb_fields` WHERE form_id = {$formId} AND parent_id = {$colId}")->fetchColumn();
            $pdo->prepare('INSERT INTO `fb_fields` (form_id, type, label, field_key, parent_id, sort_order) VALUES (?, ?, ?, ?, ?, ?)')
                ->execute([$formId, $type, $types[$type]['label'], $key, $colId, $maxSort + 10]);
            $newId = (int)$pdo->lastInsertId();
            if ($type === 'intl_phone') $pdo->prepare('UPDATE fb_fields SET settings_json = ? WHERE id = ?')->execute([fb_json_encode(['country_field'=>$countryKey]),$newId]);
            if ($index < 999) {
                // reposition
                $st = $pdo->prepare('SELECT id FROM `fb_fields` WHERE form_id = ? AND parent_id = ? AND id != ? ORDER BY sort_order, id');
                $st->execute([$formId, $colId, $newId]);
                $ids = $st->fetchAll(PDO::FETCH_COLUMN) ?: [];
                array_splice($ids, min($index, count($ids)), 0, [$newId]);
                $u = $pdo->prepare('UPDATE `fb_fields` SET sort_order = ? WHERE id = ?');
                foreach ($ids as $p => $id) $u->execute([($p + 1) * 10, (int)$id]);
            }
            $touch();
            fb_json(['ok' => true, 'id' => $newId, 'html' => fb_render_canvas($form, fb_get_tree($pdo, $formId))]);
        }

        case 'move': {
            $id = (int)($_POST['id'] ?? 0);
            $parent = max(0, (int)($_POST['parent'] ?? 0));
            $index = max(0, (int)($_POST['index'] ?? 0));
            $n = $node($id);
            if ($n === null) fb_json(['ok' => false, 'error' => 'Node not found'], 404);
            if ($parent > 0) {
                $p = $node($parent);
                if ($p === null) fb_json(['ok' => false, 'error' => 'Parent not found'], 404);
                // fields go into cols; rows stay at root; cols stay in their row
                if ($n['type'] === 'row' || $p['type'] !== 'col' || $n['type'] === 'col') fb_json(['ok' => false, 'error' => 'Invalid move'], 422);
            } elseif ($n['type'] !== 'row') {
                fb_json(['ok' => false, 'error' => 'Only rows move at root'], 422);
            }
            $oldParent = (int)$n['parent_id'];
            $pdo->prepare('UPDATE `fb_fields` SET parent_id = ? WHERE id = ?')->execute([$parent, $id]);
            $st = $pdo->prepare('SELECT id FROM `fb_fields` WHERE form_id = ? AND parent_id = ? AND id != ? ORDER BY sort_order, id');
            $st->execute([$formId, $parent, $id]);
            $ids = $st->fetchAll(PDO::FETCH_COLUMN) ?: [];
            array_splice($ids, min($index, count($ids)), 0, [$id]);
            $u = $pdo->prepare('UPDATE `fb_fields` SET sort_order = ? WHERE id = ?');
            foreach ($ids as $p => $nid) $u->execute([($p + 1) * 10, (int)$nid]);
            if ($oldParent !== $parent) $renumber($oldParent);
            $touch();
            fb_json(['ok' => true, 'html' => fb_render_canvas($form, fb_get_tree($pdo, $formId))]);
        }

        case 'delete': {
            // Soft delete: move node (+ descendants) to Bin. Restorable via Bin page.
            $id = (int)($_POST['id'] ?? 0);
            $n = $node($id);
            if ($n === null) fb_json(['ok' => false, 'error' => 'Node not found'], 404);
            $deleteIds = [$id];
            $collectSubtree = static function (int $rootId) use ($pdo, $formId, &$deleteIds, &$collectSubtree): void {
                $st = $pdo->prepare('SELECT id FROM fb_fields WHERE form_id = ? AND parent_id = ? AND deleted_at IS NULL');
                $st->execute([$formId, $rootId]);
                foreach ($st->fetchAll(PDO::FETCH_COLUMN) ?: [] as $childId) { $deleteIds[] = (int)$childId; $collectSubtree((int)$childId); }
            };
            if (in_array($n['type'], ['row', 'col'], true)) $collectSubtree($id);
            $deleting = array_fill_keys($deleteIds, true);
            $countryKeys = [];
            $activeFields = fb_get_fields($pdo, $formId);
            foreach ($activeFields as $field) if (isset($deleting[(int)$field['id']])) {
                if ($field['type'] === 'country') $countryKeys[] = $field['field_key'];
            }
            foreach ($activeFields as $field) {
                if (isset($deleting[(int)$field['id']]) || $field['type'] !== 'intl_phone') continue;
                if (in_array(fb_field_settings($field)['country_field'] ?? '', $countryKeys, true)) fb_json(['ok'=>false,'error'=>'Delete the linked international phone field first'], 422);
            }
            $currentFields = fb_get_fields($pdo, $formId);
            $nextFields = array_values(array_filter($currentFields, static fn(array $field): bool => !isset($deleting[(int)$field['id']])));
            $deletedFieldKeys = array_map(static fn(array $field): string => (string)$field['field_key'], array_values(array_filter($currentFields, static fn(array $field): bool => isset($deleting[(int)$field['id']]))));
            fb_assert_capacity_configuration($pdo, $formId, $currentFields, $nextFields);
            $trashSubtree = static function (int $rootId) use ($pdo, $formId, &$trashSubtree): void {
                $st = $pdo->prepare('SELECT id, type FROM `fb_fields` WHERE form_id = ? AND parent_id = ?');
                $st->execute([$formId, $rootId]);
                foreach ($st->fetchAll(PDO::FETCH_ASSOC) ?: [] as $ch) {
                    if (in_array($ch['type'], ['row', 'col'], true)) $trashSubtree((int)$ch['id']);
                    $pdo->prepare('UPDATE `fb_fields` SET deleted_at = NOW() WHERE id = ?')->execute([(int)$ch['id']]);
                }
            };
            if (in_array($n['type'], ['row', 'col'], true)) $trashSubtree($id);
            $pdo->prepare('UPDATE `fb_fields` SET deleted_at = NOW() WHERE id = ? AND form_id = ?')->execute([$id, $formId]);
            $formSettings = fb_form_settings($form);
            if (in_array((string)$formSettings['success_detail_field'], $deletedFieldKeys, true)) {
                $formSettings['success_detail_field'] = '';
                $pdo->prepare('UPDATE fb_forms SET settings_json = ? WHERE id = ?')->execute([fb_json_encode($formSettings), $formId]);
            }
            $touch();
            fb_json(['ok' => true, 'html' => fb_render_canvas($form, fb_get_tree($pdo, $formId))]);
        }

        case 'field_form': {
            $id = (int)($_POST['id'] ?? 0);
            $n = $node($id);
            if ($n === null || !empty($types[$n['type']]['container'])) fb_json(['ok' => false, 'error' => 'Field not found'], 404);
            if (in_array($n['type'], ['richtext', 'raw_html'], true) && !$canUnsafeCode) fb_json(['ok' => false, 'error' => 'Unsafe-code permission required'], 403);
            $countryFields = array_values(array_filter(fb_get_fields($pdo, $formId, false), static fn(array $field): bool => $field['type'] === 'country'));
            fb_json(['ok' => true, 'html' => fb_render_field_form($n, $countryFields)]);
        }

        case 'save_field': {
            $id = (int)($_POST['field_id'] ?? 0);
            $n = $node($id);
            if ($n === null) fb_json(['ok' => false, 'error' => 'Field not found'], 404);
            // Type is immutable after creation.
            $type = (string)$n['type'];
            $label = trim((string)($_POST['label'] ?? ''));
            $required = !empty($_POST['required']);
            $hidden = !empty($_POST['is_hidden']);
            $key = fb_normalize_key((string)($_POST['field_key'] ?? '') !== '' ? (string)$_POST['field_key'] : ($label !== '' ? $label : (string)$n['field_key']));
            $base = $key; $i = 2;
            while (true) {
                $st = $pdo->prepare('SELECT COUNT(*) FROM `fb_fields` WHERE form_id = ? AND field_key = ? AND id != ? AND deleted_at IS NULL');
                $st->execute([$formId, $key, $id]);
                if ((int)$st->fetchColumn() === 0) break;
                $key = $base . '_' . $i++;
            }
            $options = [];
            if (!empty($types[$type]['options'])) {
                $options = fb_parse_option_lines((string)($_POST['options'] ?? ''), $type);
            }
            $validation = fb_field_validation($n);
            if ($type === 'number') {
                unset($validation['min'], $validation['max']);
                if (trim((string)($_POST['v_min'] ?? '')) !== '') $validation['min'] = trim((string)$_POST['v_min']);
                if (trim((string)($_POST['v_max'] ?? '')) !== '') $validation['max'] = trim((string)$_POST['v_max']);
            } elseif (in_array($type, ['text', 'tel', 'intl_phone', 'textarea'], true)) {
                unset($validation['maxlength'], $validation['pattern']);
                if ((int)($_POST['v_maxlength'] ?? 0) > 0) $validation['maxlength'] = (int)$_POST['v_maxlength'];
                if (trim((string)($_POST['v_pattern'] ?? '')) !== '') $validation['pattern'] = trim((string)$_POST['v_pattern']);
            } elseif (in_array($type, ['file', 'image'], true)) {
                $maxMbRaw = $_POST['v_maxmb'] ?? null;
                $maxFilesRaw = $_POST['v_max_files'] ?? null;
                $extensionsRaw = $_POST['v_exts'] ?? null;
                if (!is_string($maxMbRaw) || preg_match('/\A\d+\z/', $maxMbRaw) !== 1 || (int)$maxMbRaw < 1 || (int)$maxMbRaw > 25) {
                    fb_json(['ok' => false, 'error' => __('Max size must be a whole number from 1 to 25 MB.')], 422);
                }
                if (!is_string($maxFilesRaw) || preg_match('/\A\d+\z/', $maxFilesRaw) !== 1 || (int)$maxFilesRaw < 1 || (int)$maxFilesRaw > FB_UPLOAD_MAX_FILES) {
                    fb_json(['ok' => false, 'error' => __('Max files is invalid.')], 422);
                }
                if (!is_string($extensionsRaw)) fb_json(['ok' => false, 'error' => __('Allowed extensions are invalid.')], 422);
                $extensionParts = explode(',', $extensionsRaw);
                $exts = array_map(static fn(string $extension): string => strtolower(trim($extension, " .\t\n\r\0\x0B")), $extensionParts);
                $allowedExtensions = $type === 'image' ? ['jpg', 'jpeg', 'png', 'webp'] : ['jpg', 'jpeg', 'png', 'webp', 'pdf'];
                if ($exts === [] || in_array('', $exts, true) || array_diff($exts, $allowedExtensions) !== []) {
                    fb_json(['ok' => false, 'error' => __('Allowed extensions contain an unsupported value.')], 422);
                }
                $validation['max_bytes'] = (int)$maxMbRaw * 1024 * 1024;
                $validation['max_files'] = (int)$maxFilesRaw;
                $validation['exts'] = array_values(array_unique($exts));
                if (is_array($validation['max_bytes_by_ext'] ?? null)) {
                    $validation['max_bytes_by_ext'] = array_intersect_key($validation['max_bytes_by_ext'], array_fill_keys($validation['exts'], true));
                    foreach ($validation['max_bytes_by_ext'] as &$extensionBytes) $extensionBytes = min((int)$extensionBytes, $validation['max_bytes']);
                    unset($extensionBytes);
                    if ($validation['max_bytes_by_ext'] === []) unset($validation['max_bytes_by_ext']);
                }
            }
            // Type-specific element settings (merge: preserve existing keys)
            $settings = fb_field_settings($n);
            if ($type === 'intl_phone') {
                $countryKey = fb_normalize_key((string)($_POST['s_country_field'] ?? ''));
                $country = $pdo->prepare("SELECT required,is_hidden FROM fb_fields WHERE form_id = ? AND field_key = ? AND type = 'country' AND deleted_at IS NULL LIMIT 1");
                $country->execute([$formId, $countryKey]);
                $countryState = $country->fetch(PDO::FETCH_ASSOC);
                if (!is_array($countryState) || !empty($countryState['is_hidden']) || ($required && empty($countryState['required']))) fb_json(['ok' => false, 'error' => 'Select a visible country field; required phones need a required country'], 422);
                $settings['country_field'] = $countryKey;
            } elseif ($type === 'heading') {
                $lvl = (string)($_POST['s_level'] ?? 'h2');
                $settings['level'] = in_array($lvl, FB_HEADING_LEVELS, true) ? $lvl : 'h2';
            } elseif ($type === 'richtext' || $type === 'raw_html') {
                if (!$canUnsafeCode) fb_json(['ok' => false, 'error' => 'Unsafe-code permission required'], 403);
                $settings['html'] = (string)($_POST['s_html'] ?? '');
            } elseif ($type === 'image_block') {
                $settings['url'] = trim((string)($_POST['s_url'] ?? ''));
                $settings['alt'] = trim((string)($_POST['s_alt'] ?? ''));
                $settings['caption'] = trim((string)($_POST['s_caption'] ?? ''));
                $w = trim((string)($_POST['s_width'] ?? ''));
                if (in_array($w, ['25', '50', '75'], true)) $settings['width'] = $w; else unset($settings['width']);
            } elseif (in_array($type, ['file', 'image'], true)) {
                $previewMode = $_POST['s_preview_mode'] ?? null;
                $description = $_POST['s_upload_description_html'] ?? null;
                if (!is_string($previewMode) || !in_array($previewMode, ['none', 'icon', 'real'], true)) {
                    fb_json(['ok' => false, 'error' => __('Preview mode is invalid.')], 422);
                }
                if (!is_string($description) || mb_strlen($description, 'UTF-8') > FB_UPLOAD_DESCRIPTION_MAX_LENGTH) {
                    fb_json(['ok' => false, 'error' => __('Upload description is invalid or too long.')], 422);
                }
                if (!function_exists('fb_sanitize_upload_description')) {
                    fb_json(['ok' => false, 'error' => __('Upload description sanitizer is unavailable.')], 500);
                }
                $settings['upload_description_html'] = fb_sanitize_upload_description($description);
                $settings['preview_mode'] = $previewMode;
            }
            // Alignment (all fields & elements)
            $al = (string)($_POST['s_align'] ?? '');
            if (in_array($al, ['center', 'right'], true)) $settings['align'] = $al; else unset($settings['align']);
            $va = (string)($_POST['s_valign'] ?? '');
            if (in_array($va, ['middle', 'bottom'], true)) $settings['valign'] = $va; else unset($settings['valign']);
            unset($settings['close_form_date']);
            $dependants = [];
            if ($type === 'country') {
                foreach (fb_get_fields($pdo, $formId) as $field) if ($field['type'] === 'intl_phone' && (fb_field_settings($field)['country_field'] ?? '') === $n['field_key']) $dependants[] = $field;
                if ($hidden && $dependants !== []) fb_json(['ok'=>false,'error'=>'A linked international phone requires this country field to remain visible'], 422);
                foreach ($dependants as $dependant) if (!empty($dependant['required']) && !$required) fb_json(['ok'=>false,'error'=>'A required international phone requires this country field'], 422);
            }
            $nextField = $n;
            $nextField['field_key'] = $key;
            $nextField['is_hidden'] = $hidden ? 1 : 0;
            $nextField['options_json'] = $options ? fb_json_encode($options) : null;
            $currentFields = fb_get_fields($pdo, $formId);
            $nextFields = array_map(static fn(array $field): array => (int)$field['id'] === $id ? $nextField : $field, $currentFields);
            fb_assert_submission_field_key_transition($pdo, $formId, $currentFields, $nextFields);
            fb_assert_capacity_configuration($pdo, $formId, $currentFields, $nextFields);
            $pdo->beginTransaction();
            try {
                $pdo->prepare('UPDATE `fb_fields` SET label = ?, field_key = ?, placeholder = ?, help_text = ?, required = ?, is_hidden = ?, options_json = ?, validation_json = ?, settings_json = ? WHERE id = ? AND form_id = ?')
                    ->execute([$label, $key, trim((string)($_POST['placeholder'] ?? '')) ?: null, trim((string)($_POST['help_text'] ?? '')) ?: null,
                        $required ? 1 : 0, $hidden ? 1 : 0, $options ? fb_json_encode($options) : null,
                        $validation ? fb_json_encode($validation) : null, $settings ? fb_json_encode($settings) : null, $id, $formId]);
                if ($type === 'country' && $key !== $n['field_key']) foreach ($dependants as $dependant) {
                    $dependentSettings = fb_field_settings($dependant); $dependentSettings['country_field'] = $key;
                    $pdo->prepare('UPDATE fb_fields SET settings_json = ? WHERE id = ? AND form_id = ?')->execute([fb_json_encode($dependentSettings),(int)$dependant['id'],$formId]);
                }
                if ($type === 'date' && $key !== $n['field_key']) foreach ($currentFields as $candidate) {
                    if ((int)$candidate['id'] === $id || $candidate['type'] !== 'date') continue;
                    $candidateValidation = fb_field_validation($candidate);
                    $changed = false;
                    foreach (['after_field', 'before_field'] as $dateRule) if (($candidateValidation[$dateRule] ?? '') === $n['field_key']) {
                        $candidateValidation[$dateRule] = $key;
                        $changed = true;
                    }
                    if ($changed) $pdo->prepare('UPDATE fb_fields SET validation_json = ? WHERE id = ? AND form_id = ?')->execute([fb_json_encode($candidateValidation),(int)$candidate['id'],$formId]);
                }
                if ($key !== $n['field_key']) fb_cascade_trashed_field_key_references($pdo, $formId, (string)$n['field_key'], $key);
                $formSettings = fb_form_settings($form); $formSettingsChanged = false;
                if ($key !== $n['field_key']) {
                    $formSettings['columns'] = array_map(static fn(string $column): string => $column === (string)$n['field_key'] ? $key : $column, $formSettings['columns']);
                    foreach (['confirmation_email_field', 'reply_to_email_field', 'success_detail_field'] as $reference) if ((string)$formSettings[$reference] === (string)$n['field_key']) $formSettings[$reference] = $key;
                    foreach ($formSettings['translations'] as &$translation) if (is_array($translation['fields'] ?? null) && array_key_exists((string)$n['field_key'], $translation['fields'])) {
                        $translation['fields'][$key] = $translation['fields'][(string)$n['field_key']];
                        unset($translation['fields'][(string)$n['field_key']]);
                    }
                    unset($translation);
                    $formSettingsChanged = true;
                }
                if ($hidden && (string)$formSettings['success_detail_field'] === $key) {
                    $formSettings['success_detail_field'] = '';
                    $formSettingsChanged = true;
                }
                if ($formSettingsChanged) {
                    $pdo->prepare('UPDATE fb_forms SET settings_json = ? WHERE id = ?')->execute([fb_json_encode($formSettings), $formId]);
                }
                $touch();
                $pdo->commit();
            } catch (Throwable $error) { if ($pdo->inTransaction()) $pdo->rollBack(); throw $error; }
            fb_json(['ok' => true, 'html' => fb_render_canvas($form, fb_get_tree($pdo, $formId))]);
        }

        default:
            fb_json(['ok' => false, 'error' => 'Unknown action'], 422);
    }
} catch (InvalidArgumentException $e) {
    fb_json(['ok' => false, 'error' => $e->getMessage()], 422);
} catch (UnexpectedValueException $e) {
    fb_json(['ok' => false, 'error' => $e->getMessage(), 'conflict' => true], 409);
} catch (Throwable $e) {
    error_log('[form-builder] builder action failed: ' . $e->getMessage());
    fb_json(['ok' => false, 'error' => 'Server error. Please try again.'], 500);
}
