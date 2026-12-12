<?php
// /plugins/form-builder/plugin.php
declare(strict_types=1);

if (!defined('DASHBOARD_CONTEXT') && !defined('PLUGIN_SYSTEM_LOADED')) {
    return;
}

// Submit endpoint for all public forms. Dedicated prefix; forms (rendered via
// the [form slug="..."] shortcode) POST multipart to /form-submit/ (trailing slash).
if (function_exists('register_frontend_route')) {
    register_frontend_route('form-submit', PLUGIN_PATH . '/form-builder/public/submit.php', ['match' => 'exact', 'methods' => ['POST']]);
    register_frontend_route('form-builder-time', PLUGIN_PATH . '/form-builder/public/time.php', ['match' => 'exact', 'methods' => ['GET']]);
    // Builder AJAX endpoint (admin-authenticated, JSON). Frontend route keeps
    // output clean of theme markup.
    register_frontend_route('fb-builder', PLUGIN_PATH . '/form-builder/admin/ajax.php', ['match' => 'exact', 'methods' => ['POST']]);
    register_frontend_route('fb-visual-builder', PLUGIN_PATH . '/form-builder/admin/visual-ajax.php', ['match' => 'exact', 'methods' => ['POST']]);
    register_frontend_route('fb-visual-preview', PLUGIN_PATH . '/form-builder/admin/visual-preview.php', ['match' => 'exact', 'methods' => ['GET']]);
}

const FB_SECRET_KEY = 'form_builder_secret';
const FB_RECAPTCHA_SITEKEY_KEY = 'form_builder_recaptcha_sitekey';
const FB_RECAPTCHA_SECRET_KEY = 'form_builder_recaptcha_secret';
const FB_OPTION_CAPACITY_MAX = 1000000;
const FB_TRACKED_CAPACITY_OPTIONS_MAX = 500;
const FB_UPLOAD_MAX_FILES = 20;
const FB_UPLOAD_MAX_TOTAL_FILES = 50;
const FB_UPLOAD_DESCRIPTION_MAX_LENGTH = 20000;

require_once __DIR__ . '/includes/countries.php';

function fb_get_secret(PDO $pdo): string {
    $secret = settings_get($pdo, FB_SECRET_KEY, '');
    if (is_string($secret) && strlen($secret) >= 32) {
        return $secret;
    }
    $secret = bin2hex(random_bytes(32));
    settings_set($pdo, FB_SECRET_KEY, $secret, 1);
    return $secret;
}

function fb_assert_schema(PDO $pdo): void {
    static $checked = [];
    $key = spl_object_id($pdo);
    if (isset($checked[$key])) return;
    $st = $pdo->query("SELECT reference_code, workflow_status, updated_at FROM fb_submissions LIMIT 0");
    if (!$st) throw new RuntimeException('Form Builder migrations are incomplete.');
    if (!$pdo->query('SELECT definition_id FROM fb_import_ledger LIMIT 0') || !$pdo->query('SELECT source_namespace FROM fb_submission_imports LIMIT 0')) throw new RuntimeException('Form Builder import migrations are incomplete.');
    if (!$pdo->query('SELECT form_id, revision, published_sha256 FROM fb_builder_drafts LIMIT 0')) throw new RuntimeException('Form Builder visual draft migration is incomplete.');
    $checked[$key] = true;
}

function fb_acquire_form_mutation_lock(PDO $pdo, int $formId, int $timeoutSeconds = 5): string {
    if ($formId < 1) throw new InvalidArgumentException('Invalid form lock.');
    $database = (string)$pdo->query('SELECT DATABASE()')->fetchColumn();
    if ($database === '') throw new RuntimeException('No selected database for form lock.');
    $name = 'fb:' . substr(hash('sha256', $database), 0, 20) . ':form:' . $formId;
    $statement = $pdo->prepare('SELECT GET_LOCK(?, ?)');
    $statement->execute([$name, max(0, min(30, $timeoutSeconds))]);
    if ((int)$statement->fetchColumn() !== 1) throw new UnexpectedValueException('This form is being changed in another session.');
    return $name;
}

function fb_release_form_mutation_lock(PDO $pdo, string $name): void {
    try {
        $statement = $pdo->prepare('SELECT RELEASE_LOCK(?)');
        $statement->execute([$name]);
    } catch (Throwable $error) {
        error_log('[form-builder] unable to release form lock: ' . $error->getMessage());
    }
}

/** @deprecated Runtime schema mutation was removed in 1.6.0. */
function fb_ensure_schema(PDO $pdo): void { fb_assert_schema($pdo); }

// ---------------- Field type registry ----------------
// group: 'input' = fillable by the visitor; 'element' = display-only content.
// editor: panel editor kind for elements ('quill' | 'code' | 'media').
function fb_field_types(): array {
    return [
        'row'       => ['label' => 'Row',         'container' => true],
        'col'       => ['label' => 'Column',      'container' => true],
        'text'      => ['label' => 'Text',        'input' => true, 'group' => 'input'],
        'email'     => ['label' => 'Email',       'input' => true, 'group' => 'input'],
        'tel'       => ['label' => 'Phone',       'input' => true, 'group' => 'input'],
        'country'   => ['label' => 'Country',     'input' => true, 'group' => 'input'],
        'intl_phone'=> ['label' => 'International Phone', 'input' => true, 'group' => 'input'],
        'number'    => ['label' => 'Number',      'input' => true, 'group' => 'input'],
        'textarea'  => ['label' => 'Textarea',    'input' => true, 'group' => 'input'],
        'date'      => ['label' => 'Date',        'input' => true, 'group' => 'input'],
        'select'    => ['label' => 'Select',      'input' => true, 'group' => 'input', 'options' => true],
        'radio'     => ['label' => 'Radio',       'input' => true, 'group' => 'input', 'options' => true],
        'checkbox'  => ['label' => 'Checkbox',    'input' => true, 'group' => 'input', 'options' => true, 'multi' => true],
        'file'      => ['label' => 'File Upload', 'input' => true, 'group' => 'input', 'file' => true],
        'image'     => ['label' => 'Image Upload','input' => true, 'group' => 'input', 'file' => true, 'image' => true],
        'heading'   => ['label' => 'Heading',     'display' => true, 'group' => 'element'],
        'paragraph' => ['label' => 'Paragraph',   'display' => true, 'group' => 'element'],
        'divider'   => ['label' => 'Divider',     'display' => true, 'group' => 'element'],
        'richtext'  => ['label' => 'Rich Text',   'display' => true, 'group' => 'element', 'editor' => 'quill'],
        'image_block' => ['label' => 'Image',     'display' => true, 'group' => 'element', 'editor' => 'media'],
        'raw_html'  => ['label' => 'Raw HTML',    'display' => true, 'group' => 'element', 'editor' => 'code'],
        'total'     => ['label' => 'Total',        'display' => true, 'group' => 'element'],
    ];
}

const FB_HEADING_LEVELS = ['h1', 'h2', 'h3', 'h4', 'h5', 'h6'];

// Accent color presets for the public form. Each preset is a complete
// contrast-safe mini palette: accent, deep shade, text-on-accent, soft tint,
// and a light background tint for the wrapper gradient.
// Scoped to .fb-wrap via CSS variables — no leakage into site themes.
function fb_accent_presets(): array {
    return [
        'green'  => ['label' => 'Hijau',   'accent' => '#2b7a4a', 'deep' => '#1c5633', 'on' => '#ffffff', 'soft' => 'rgba(43 122 74 / .12)',  'bg' => '#f4f7f2'],
        'blue'   => ['label' => 'Biru',    'accent' => '#2563eb', 'deep' => '#1d4ed8', 'on' => '#ffffff', 'soft' => 'rgba(37 99 235 / .12)',  'bg' => '#f0f5fe'],
        'aqua'   => ['label' => 'Aqua',    'accent' => '#0891b2', 'deep' => '#155e75', 'on' => '#ffffff', 'soft' => 'rgba(8 145 178 / .12)',  'bg' => '#effbfc'],
        'red'    => ['label' => 'Merah',   'accent' => '#dc2626', 'deep' => '#991b1b', 'on' => '#ffffff', 'soft' => 'rgba(220 38 38 / .10)',  'bg' => '#fdf3f3'],
        'yellow' => ['label' => 'Kuning',  'accent' => '#ca8a04', 'deep' => '#854d0e', 'on' => '#ffffff', 'soft' => 'rgba(202 138 4 / .14)',  'bg' => '#fdf9ec'],
        'orange' => ['label' => 'Orange',  'accent' => '#ea580c', 'deep' => '#9a3412', 'on' => '#ffffff', 'soft' => 'rgba(234 88 12 / .12)',  'bg' => '#fdf4ee'],
        'purple' => ['label' => 'Ungu',    'accent' => '#7c3aed', 'deep' => '#5b21b6', 'on' => '#ffffff', 'soft' => 'rgba(124 58 237 / .12)', 'bg' => '#f6f2fe'],
        'white'  => ['label' => 'Putih',   'accent' => '#cbd5e1', 'deep' => '#64748b', 'on' => '#0f172a', 'soft' => 'rgba(100 116 139 / .16)','bg' => '#f8fafc'],
        'black'  => ['label' => 'Hitam',   'accent' => '#1f2937', 'deep' => '#030712', 'on' => '#ffffff', 'soft' => 'rgba(31 41 55 / .12)',   'bg' => '#f3f4f6'],
        'pink'   => ['label' => 'Pink',    'accent' => '#db2777', 'deep' => '#9d174d', 'on' => '#ffffff', 'soft' => 'rgba(219 39 119 / .12)', 'bg' => '#fdf2f8'],
        'gray'   => ['label' => 'Abu-abu', 'accent' => '#6b7280', 'deep' => '#374151', 'on' => '#ffffff', 'soft' => 'rgba(107 114 128 / .14)','bg' => '#f4f5f7'],
        'navy'   => ['label' => 'Navy',    'accent' => '#1b3a6b', 'deep' => '#0c2340', 'on' => '#ffffff', 'soft' => 'rgba(27 58 107 / .12)',  'bg' => '#f0f4fa'],
        'gold'   => ['label' => 'Gold',    'accent' => '#b8860b', 'deep' => '#7a5a08', 'on' => '#1c1917', 'soft' => 'rgba(184 134 11 / .14)', 'bg' => '#faf6ea'],
    ];
}

// Inline CSS-variable style for a form's accent preset ('' = default green).
function fb_accent_style(array $settings): string {
    $presets = fb_accent_presets();
    $key = (string)($settings['accent'] ?? 'green');
    if (!isset($presets[$key]) || $key === 'green') return '';
    $p = $presets[$key];
    return '--fb-accent:' . $p['accent'] . ';--fb-accent-deep:' . $p['deep'] . ';--fb-on-accent:' . $p['on'] . ';--fb-accent-soft:' . $p['soft'] . ';--fb-bg:' . $p['bg'] . ';';
}

function fb_sanitize_upload_description(string $html): string {
    if (str_contains($html, "\0") || mb_strlen($html, 'UTF-8') > FB_UPLOAD_DESCRIPTION_MAX_LENGTH) {
        throw new InvalidArgumentException('Upload description is invalid or too long.');
    }
    $html = preg_replace('/\A(?:\s*<\?xml\b[^?]*\?>)+\s*/i', '', $html) ?? '';
    if (function_exists('cms_sanitize_restricted_html')) {
        $sanitized = (string)cms_sanitize_restricted_html($html);
    } else {
        $html = strip_tags($html, '<p><br><strong><em><ul><ol><li><a>');
        $sanitized = preg_replace_callback('/<\/?([a-z0-9]+)(?:\s[^>]*)?>/i', static function (array $match): string {
            $tag = strtolower($match[1]);
            if (str_starts_with($match[0], '</')) return '</' . $tag . '>';
            if ($tag !== 'a') return '<' . $tag . '>';
            if (preg_match('/\shref\s*=\s*(["\'])(.*?)\1/is', $match[0], $href) !== 1) return '<a>';
            $url = html_entity_decode($href[2], ENT_QUOTES | ENT_HTML5, 'UTF-8');
            if ($url !== '' && $url[0] !== '/' && $url[0] !== '#' && preg_match('#\Ahttps?://#i', $url) !== 1 && preg_match('/\Amailto:/i', $url) !== 1) return '<a>';
            return '<a href="' . htmlspecialchars($url, ENT_QUOTES, 'UTF-8') . '" rel="nofollow noopener">';
        }, $html) ?? '';
    }
    $sanitized = preg_replace('/\A(?:\s*<\?xml\b[^?]*\?>)+\s*/i', '', $sanitized) ?? '';
    if (str_contains($sanitized, "\0") || mb_strlen($sanitized, 'UTF-8') > FB_UPLOAD_DESCRIPTION_MAX_LENGTH) {
        throw new InvalidArgumentException('Sanitized upload description is too long.');
    }
    return $sanitized;
}

function fb_upload_max_files(array $field): int {
    $maxFiles = fb_field_validation($field)['max_files'] ?? 1;
    return is_int($maxFiles) && $maxFiles >= 1 && $maxFiles <= FB_UPLOAD_MAX_FILES ? $maxFiles : 1;
}

function fb_upload_policy(array $field): array {
    $validation = fb_field_validation($field);
    $settings = fb_field_settings($field);
    $isImage = (string)($field['type'] ?? '') === 'image';
    $previewMode = $settings['preview_mode'] ?? ($isImage ? 'real' : 'icon');
    if (!is_string($previewMode) || !in_array($previewMode, ['none', 'icon', 'real'], true)) $previewMode = $isImage ? 'real' : 'icon';
    return [
        'max_files' => fb_upload_max_files($field),
        'max_bytes' => max(1, min(25 * 1024 * 1024, (int)($validation['max_bytes'] ?? 5 * 1024 * 1024))),
        'exts' => $isImage
            ? (array)($validation['exts'] ?? ['jpg', 'jpeg', 'png', 'webp'])
            : (array)($validation['exts'] ?? ['jpg', 'jpeg', 'png', 'webp', 'pdf']),
        'max_bytes_by_ext' => is_array($validation['max_bytes_by_ext'] ?? null) ? $validation['max_bytes_by_ext'] : [],
        'description_html' => (string)($settings['upload_description_html'] ?? ''),
        'preview_mode' => $previewMode,
        'image' => $isImage,
    ];
}

/** Normalize a scalar or arbitrarily nested PHP upload entry into leaf file entries. */
function fb_normalize_uploaded_files(mixed $upload): array {
    if (!is_array($upload) || !array_key_exists('name', $upload)) return [];
    $files = [];
    $walk = static function (mixed $name, array $path) use (&$walk, &$files, $upload): void {
        if (is_array($name)) {
            foreach ($name as $key => $child) $walk($child, [...$path, $key]);
            return;
        }
        $read = static function (mixed $value, array $segments): mixed {
            foreach ($segments as $segment) {
                if (!is_array($value) || !array_key_exists($segment, $value)) return null;
                $value = $value[$segment];
            }
            return $value;
        };
        $file = [];
        foreach (['name', 'type', 'tmp_name', 'error', 'size', 'full_path'] as $property) {
            if (array_key_exists($property, $upload)) $file[$property] = $read($upload[$property], $path);
        }
        if ((int)($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) $files[] = $file;
    };
    $walk($upload['name'], []);
    return $files;
}

function fb_count_uploaded_files(array $uploads): int {
    $count = 0;
    foreach ($uploads as $upload) $count += count(fb_normalize_uploaded_files($upload));
    return $count;
}

/** Normalize legacy attachment metadata objects and multi-file lists to a list. */
function fb_normalize_stored_attachments(mixed $metadata): array {
    if (!is_array($metadata) || $metadata === []) return [];
    if (array_is_list($metadata)) return array_values($metadata);
    foreach (['stored', 'original', 'mime', 'size', 'sha256'] as $key) {
        if (array_key_exists($key, $metadata)) return [$metadata];
    }
    return [];
}

// Per-field type-specific settings (heading level, rich text/html content, image data).
function fb_field_settings(array $f): array {
    $s = json_decode((string)($f['settings_json'] ?? ''), true);
    if (!is_array($s)) return [];
    unset($s['close_form_date']);
    if (in_array((string)($f['type'] ?? ''), ['file', 'image'], true) && array_key_exists('upload_description_html', $s)) {
        try {
            $s['upload_description_html'] = is_string($s['upload_description_html']) ? fb_sanitize_upload_description($s['upload_description_html']) : '';
        } catch (InvalidArgumentException) {
            $s['upload_description_html'] = '';
        }
    }
    return $s;
}

function fb_normalize_key(string $s): string {
    $s = strtolower(trim($s));
    $s = preg_replace('/[^a-z0-9]+/', '_', $s) ?? '';
    $s = trim($s, '_');
    return $s !== '' ? $s : 'field';
}

function fb_normalize_slug(string $s): string {
    $s = strtolower(trim($s));
    $s = preg_replace('/[^a-z0-9_-]+/', '_', $s) ?? '';
    $s = trim($s, '_-');
    $s = rtrim(substr($s, 0, 80), '_-');
    return $s !== '' ? $s : 'form';
}

function fb_unique_form_slug(PDO $pdo, string $candidate, int $excludeId = 0): string {
    $base = fb_normalize_slug($candidate);
    $slug = $base;
    $i = 2;
    $check = $pdo->prepare('SELECT COUNT(*) FROM `fb_forms` WHERE slug = ? AND id != ?');
    while (true) {
        $check->execute([$slug, $excludeId]);
        if ((int)$check->fetchColumn() === 0) return $slug;
        $suffix = '-' . $i++;
        $stem = rtrim(substr($base, 0, 80 - strlen($suffix)), '_-');
        $slug = ($stem !== '' ? $stem : 'form') . $suffix;
    }
}

// ---------------- Form accessors ----------------
function fb_get_form(PDO $pdo, int $id): ?array {
    $st = $pdo->prepare('SELECT * FROM `fb_forms` WHERE id = ? LIMIT 1');
    $st->execute([$id]);
    $row = $st->fetch(PDO::FETCH_ASSOC);
    return is_array($row) ? $row : null;
}

function fb_get_form_by_slug(PDO $pdo, string $slug): ?array {
    $st = $pdo->prepare('SELECT * FROM `fb_forms` WHERE slug = ? LIMIT 1');
    $st->execute([$slug]);
    $row = $st->fetch(PDO::FETCH_ASSOC);
    return is_array($row) ? $row : null;
}

function fb_get_fields(PDO $pdo, int $formId, bool $includeHidden = true): array {
    $sql = 'SELECT * FROM `fb_fields` WHERE form_id = ? AND deleted_at IS NULL' . ($includeHidden ? '' : ' AND is_hidden = 0') . ' ORDER BY sort_order ASC, id ASC';
    $st = $pdo->prepare($sql);
    $st->execute([$formId]);
    $rows = $st->fetchAll(PDO::FETCH_ASSOC);
    return is_array($rows) ? $rows : [];
}

// Strip layout containers (row/col) — returns only real fields.
function fb_flat_fields(array $fields): array {
    $types = fb_field_types();
    return array_values(array_filter($fields, static fn($f) => empty($types[$f['type']]['container'])));
}

// Layout tree: [ ['node'=>row, 'cols'=>[ ['node'=>col, 'fields'=>[...] ], ...] ], ... ]
function fb_get_tree(PDO $pdo, int $formId): array {
    $all = fb_get_fields($pdo, $formId);
    $byParent = [];
    foreach ($all as $f) $byParent[(int)$f['parent_id']][] = $f;
    $tree = [];
    foreach ($byParent[0] ?? [] as $row) {
        if ($row['type'] !== 'row') continue;
        $cols = [];
        foreach ($byParent[(int)$row['id']] ?? [] as $col) {
            if ($col['type'] !== 'col') continue;
            $cols[] = ['node' => $col, 'fields' => array_values(array_filter($byParent[(int)$col['id']] ?? [], static fn($x) => $x['type'] !== 'row' && $x['type'] !== 'col'))];
        }
        $tree[] = ['node' => $row, 'cols' => $cols];
    }
    return $tree;
}

function fb_field_options(array $field): array {
    $raw = json_decode((string)($field['options_json'] ?? ''), true);
    if (!is_array($raw)) return [];
    $out = [];
    foreach ($raw as $o) {
        if (!is_array($o)) continue;
        $value = (string)($o['value'] ?? '');
        if ($value === '') continue;
        $option = [
            'value' => $value,
            'label' => (string)($o['label'] ?? $value),
            'price' => (int)($o['price'] ?? 0),
        ];
        if (is_int($o['capacity'] ?? null) && $o['capacity'] >= 1 && $o['capacity'] <= FB_OPTION_CAPACITY_MAX) $option['capacity'] = $o['capacity'];
        $out[] = $option;
    }
    return $out;
}

function fb_parse_option_lines(string $source, string $type): array {
    $options = [];
    $values = [];
    foreach (preg_split('/\r?\n/', $source) ?: [] as $line) {
        if (trim($line) === '') continue;
        $parts = [''];
        $escaped = false;
        foreach (mb_str_split($line) as $character) {
            if ($escaped) {
                $parts[array_key_last($parts)] .= $character === 'n' ? "\n" : ($character === 'r' ? "\r" : $character);
                $escaped = false;
            } elseif ($character === '\\') {
                $escaped = true;
            } elseif ($character === '|') {
                $parts[] = '';
            } else {
                $parts[array_key_last($parts)] .= $character;
            }
        }
        if ($escaped) $parts[array_key_last($parts)] .= '\\';
        if (count($parts) < 2 || count($parts) > ($type === 'select' ? 4 : 3)) throw new InvalidArgumentException('Invalid option format.');

        $rawValue = trim((string)$parts[0]);
        $value = fb_normalize_key($rawValue);
        $label = trim((string)$parts[1]);
        $priceText = trim((string)($parts[2] ?? '0'));
        if ($rawValue === '' || mb_strlen($value) > 200 || $label === '' || mb_strlen($label) > 500 || isset($values[$value]) || preg_match('/\A-?\d+\z/', $priceText === '' ? '0' : $priceText) !== 1) {
            throw new InvalidArgumentException('Options require unique values, labels, and integer prices.');
        }
        $price = (int)($priceText === '' ? '0' : $priceText);
        if (abs($price) > 1000000000000) throw new InvalidArgumentException('Option price is out of range.');
        $option = ['value'=>$value, 'label'=>$label, 'price'=>$price];
        if ($type === 'select' && array_key_exists(3, $parts) && trim((string)$parts[3]) !== '') {
            $capacityText = trim((string)$parts[3]);
            if (preg_match('/\A\d+\z/', $capacityText) !== 1) throw new InvalidArgumentException('Option capacity must be a positive integer.');
            $capacity = (int)$capacityText;
            if ($capacity < 1 || $capacity > FB_OPTION_CAPACITY_MAX) throw new InvalidArgumentException('Option capacity is out of range.');
            $option['capacity'] = $capacity;
        }
        $options[] = $option;
        $values[$value] = true;
        if (count($options) > 200) throw new InvalidArgumentException('Too many options.');
    }
    return $options;
}

function fb_select_capacity_limits(array $fields): array {
    $limits = [];
    foreach ($fields as $field) {
        if (($field['type'] ?? '') !== 'select' || !empty($field['is_hidden'] ?? $field['hidden'] ?? false)) continue;
        $key = (string)($field['field_key'] ?? $field['key'] ?? '');
        if (preg_match('/\A[a-z0-9][a-z0-9_]{0,79}\z/', $key) !== 1) continue;
        $options = array_key_exists('options_json', $field) ? fb_field_options($field) : (is_array($field['options'] ?? null) ? $field['options'] : []);
        foreach ($options as $option) {
            if (!is_array($option) || !is_string($option['value'] ?? null) || !is_string($option['label'] ?? null)) continue;
            if (!isset($option['capacity'])) continue;
            $capacity = is_int($option['capacity']) ? $option['capacity'] : 0;
            if ($capacity < 1 || $capacity > FB_OPTION_CAPACITY_MAX) continue;
            $limits[$key]['label'] = (string)(($field['label'] ?? '') ?: $key);
            $limits[$key]['options'][$option['value']] = ['label'=>$option['label'], 'capacity'=>$capacity];
        }
    }
    $tracked = array_sum(array_map(static fn(array $field): int => count($field['options'] ?? []), $limits));
    if ($tracked > FB_TRACKED_CAPACITY_OPTIONS_MAX) throw new UnexpectedValueException('Too many capacity-limited options.');
    return $limits;
}

function fb_select_option_identities(array $fields): array {
    $identities = [];
    foreach ($fields as $field) {
        if (($field['type'] ?? '') !== 'select') continue;
        $key = (string)($field['field_key'] ?? $field['key'] ?? '');
        if (preg_match('/\A[a-z0-9][a-z0-9_]{0,79}\z/', $key) !== 1) continue;
        $options = array_key_exists('options_json', $field) ? fb_field_options($field) : (is_array($field['options'] ?? null) ? $field['options'] : []);
        foreach ($options as $option) if (is_array($option) && is_string($option['value'] ?? null)) $identities[$key][$option['value']] = true;
    }
    return $identities;
}

function fb_select_capacity_usage(PDO $pdo, int $formId, array $fields): array {
    $limits = fb_select_capacity_limits($fields);
    if ($limits === []) return [];
    $expressions = [];
    $aliases = [];
    $index = 0;
    foreach ($limits as $fieldKey => $field) foreach (array_keys($field['options']) as $value) {
        $alias = 'capacity_' . $index++;
        $path = '$."' . $fieldKey . '"';
        $expressions[] = 'COALESCE(SUM(JSON_UNQUOTE(JSON_EXTRACT(data_json, ' . $pdo->quote($path) . ')) = ' . $pdo->quote($value) . '),0) AS `' . $alias . '`';
        $aliases[$alias] = [$fieldKey, $value];
    }
    $statement = $pdo->prepare('SELECT ' . implode(',', $expressions) . ' FROM fb_submissions WHERE form_id = ? AND is_deleted = 0 AND data_json IS NOT NULL AND JSON_VALID(data_json)');
    $statement->execute([$formId]);
    $row = $statement->fetch(PDO::FETCH_ASSOC) ?: [];
    $usage = [];
    foreach ($aliases as $alias => [$fieldKey, $value]) $usage[$fieldKey][$value] = (int)($row[$alias] ?? 0);
    return $usage;
}

function fb_assert_capacity_configuration(PDO $pdo, int $formId, array $currentFields, array $nextFields): void {
    $current = fb_select_capacity_limits($currentFields);
    $next = fb_select_capacity_limits($nextFields);
    if ($current === [] && $next === []) return;
    $usage = fb_select_capacity_usage($pdo, $formId, array_merge($currentFields, $nextFields));
    $nextIdentities = fb_select_option_identities($nextFields);
    foreach ($current as $fieldKey => $field) foreach ($field['options'] as $value => $option) {
        if (($usage[$fieldKey][$value] ?? 0) > 0 && !isset($nextIdentities[$fieldKey][$value])) {
            throw new UnexpectedValueException('Capacity-limited field keys and option values cannot change while live submissions use them.');
        }
    }
    foreach ($next as $fieldKey => $field) foreach ($field['options'] as $value => $option) {
        if (($usage[$fieldKey][$value] ?? 0) > $option['capacity']) {
            throw new UnexpectedValueException('Option capacity cannot be lower than its current live submission count.');
        }
    }
}

function fb_assert_submission_history_field_json(PDO $pdo, int $formId): void {
    $malformed = $pdo->prepare("SELECT 1 FROM fb_submissions WHERE form_id = ? AND ((data_json IS NOT NULL AND (JSON_VALID(data_json) = 0 OR COALESCE(JSON_TYPE(IF(JSON_VALID(data_json), data_json, '{}')), '') NOT IN ('OBJECT','ARRAY'))) OR (files_json IS NOT NULL AND (JSON_VALID(files_json) = 0 OR COALESCE(JSON_TYPE(IF(JSON_VALID(files_json), files_json, '{}')), '') NOT IN ('OBJECT','ARRAY')))) LIMIT 1");
    $malformed->execute([$formId]);
    if ($malformed->fetchColumn() !== false) throw new InvalidArgumentException('Submission history contains invalid field data; field keys cannot change.');
}

function fb_submission_history_uses_field_keys(PDO $pdo, int $formId, array $keys): bool {
    if ($keys === []) return false;
    $paths = [];
    foreach (array_values(array_unique($keys, SORT_STRING)) as $key) {
        if (!is_string($key) || preg_match('/\A[a-z0-9][a-z0-9_]{0,79}\z/', $key) !== 1) throw new InvalidArgumentException('Invalid field key transition.');
        $paths[] = '$."' . $key . '"';
        if (preg_match('/\A(?:0|[1-9][0-9]*)\z/', $key) === 1) $paths[] = '$[' . $key . ']';
    }
    $placeholders = implode(',', array_fill(0, count($paths), '?'));
    $used = $pdo->prepare("SELECT 1 FROM fb_submissions WHERE form_id = ? AND ((data_json IS NOT NULL AND JSON_CONTAINS_PATH(data_json, 'one', {$placeholders})) OR (files_json IS NOT NULL AND JSON_CONTAINS_PATH(files_json, 'one', {$placeholders}))) LIMIT 1");
    $used->execute(array_merge([$formId], $paths, $paths));
    return $used->fetchColumn() !== false;
}

function fb_cascade_trashed_field_key_reference_map(PDO $pdo, int $formId, array $renames): void {
    $renameMap = [];
    foreach ($renames as $rename) {
        if (!is_array($rename) || count($rename) !== 2) throw new InvalidArgumentException('Invalid field key rename map.');
        [$oldKey, $newKey] = array_values($rename);
        if (!is_string($oldKey) || !is_string($newKey) || $oldKey === $newKey) continue;
        $renameMap['key:' . $oldKey] = $newKey;
    }
    if ($renameMap === []) return;
    $select = $pdo->prepare("SELECT id,type,validation_json,settings_json FROM fb_fields WHERE form_id = ? AND deleted_at IS NOT NULL AND type IN ('intl_phone','date')");
    $select->execute([$formId]);
    $settingsUpdate = $pdo->prepare('UPDATE fb_fields SET settings_json = ? WHERE id = ? AND form_id = ? AND deleted_at IS NOT NULL');
    $validationUpdate = $pdo->prepare('UPDATE fb_fields SET validation_json = ? WHERE id = ? AND form_id = ? AND deleted_at IS NOT NULL');
    foreach ($select->fetchAll(PDO::FETCH_ASSOC) ?: [] as $field) {
        if ($field['type'] === 'intl_phone') {
            $settings = fb_field_settings($field);
            $replacement = $renameMap['key:' . (string)($settings['country_field'] ?? '')] ?? null;
            if ($replacement !== null) {
                $settings['country_field'] = $replacement;
                $settingsUpdate->execute([fb_json_encode($settings), (int)$field['id'], $formId]);
            }
            continue;
        }
        $validation = fb_field_validation($field); $changed = false;
        foreach (['after_field', 'before_field'] as $rule) {
            $replacement = $renameMap['key:' . (string)($validation[$rule] ?? '')] ?? null;
            if ($replacement !== null) { $validation[$rule] = $replacement; $changed = true; }
        }
        if ($changed) $validationUpdate->execute([fb_json_encode($validation), (int)$field['id'], $formId]);
    }
}

function fb_cascade_trashed_field_key_references(PDO $pdo, int $formId, string $oldKey, string $newKey): void {
    fb_cascade_trashed_field_key_reference_map($pdo, $formId, [[$oldKey, $newKey]]);
}

function fb_field_restore_dependency_error(PDO $pdo, int $formId, array $field): ?string {
    if (($field['type'] ?? null) === 'intl_phone') {
        $countryKey = (string)(fb_field_settings($field)['country_field'] ?? '');
        $country = $pdo->prepare("SELECT required,is_hidden FROM fb_fields WHERE form_id = ? AND field_key = ? AND type = 'country' AND deleted_at IS NULL LIMIT 1");
        $country->execute([$formId, $countryKey]);
        $countryState = $country->fetch(PDO::FETCH_ASSOC);
        if (!is_array($countryState) || !empty($countryState['is_hidden']) || (!empty($field['required']) && empty($countryState['required']))) return 'Restore and configure the linked Country field first.';
    }
    if (($field['type'] ?? null) === 'date') {
        $date = $pdo->prepare("SELECT 1 FROM fb_fields WHERE form_id = ? AND field_key = ? AND type = 'date' AND deleted_at IS NULL LIMIT 1");
        foreach (['after_field', 'before_field'] as $rule) {
            $dateKey = (string)(fb_field_validation($field)[$rule] ?? '');
            if ($dateKey === '') continue;
            $date->execute([$formId, $dateKey]);
            if ($date->fetchColumn() === false) return "Restore the referenced Date field '{$dateKey}' first.";
        }
    }
    return null;
}

function fb_assert_submission_field_key_transition(PDO $pdo, int $formId, array $currentFields, array $nextFields, bool $protectRemoved = true): void {
    $extractKeys = static function (array $fields): array {
        $keys = [];
        foreach ($fields as $field) {
            if (!is_array($field)) continue;
            $key = (string)($field['field_key'] ?? $field['key'] ?? '');
            if (preg_match('/\A[a-z0-9][a-z0-9_]{0,79}\z/', $key) !== 1) throw new InvalidArgumentException('Invalid field key transition.');
            $keys[] = $key;
        }
        return array_values(array_unique($keys, SORT_STRING));
    };
    $currentKeys = $extractKeys($currentFields);
    $nextKeys = $extractKeys($nextFields);
    $removed = array_values(array_diff($currentKeys, $nextKeys));
    $added = array_values(array_diff($nextKeys, $currentKeys));
    if ($removed === [] && $added === []) return;

    fb_assert_submission_history_field_json($pdo, $formId);
    $protectedKeys = $protectRemoved ? array_merge($removed, $added) : $added;
    if (fb_submission_history_uses_field_keys($pdo, $formId, $protectedKeys)) throw new InvalidArgumentException('One or more field keys are locked by submission history.');

    if ($added !== []) {
        $placeholders = implode(',', array_fill(0, count($added), '?'));
        $trashed = $pdo->prepare("SELECT field_key FROM fb_fields WHERE form_id = ? AND field_key IN ({$placeholders}) AND deleted_at IS NOT NULL LIMIT 1");
        $trashed->execute(array_merge([$formId], $added));
        $trashedKey = $trashed->fetchColumn();
        if ($trashedKey !== false) throw new InvalidArgumentException("Field key '{$trashedKey}' is reserved by the Bin.");
    }
}

function fb_select_capacity_errors(PDO $pdo, int $formId, array $fields, array $submissions, array $settings = []): array {
    $limits = fb_select_capacity_limits($fields);
    if ($limits === []) return [];
    $requested = [];
    foreach ($submissions as $data) {
        if (!is_array($data)) continue;
        foreach ($limits as $fieldKey => $fieldLimit) {
            $value = $data[$fieldKey] ?? null;
            if (is_string($value) && isset($fieldLimit['options'][$value])) $requested[$fieldKey][$value] = ($requested[$fieldKey][$value] ?? 0) + 1;
        }
    }
    if ($requested === []) return [];
    $usage = fb_select_capacity_usage($pdo, $formId, $fields);
    $errors = [];
    foreach ($requested as $fieldKey => $options) foreach ($options as $value => $count) {
        $option = $limits[$fieldKey]['options'][$value];
        if (($usage[$fieldKey][$value] ?? 0) + $count <= $option['capacity']) continue;
        $errors[] = fb_message($settings, 'option_full', ['field'=>$limits[$fieldKey]['label'], 'option'=>$option['label']]);
    }
    return $errors;
}

function fb_field_validation(array $field): array {
    $raw = json_decode((string)($field['validation_json'] ?? ''), true);
    return is_array($raw) ? $raw : [];
}

function fb_default_settings(): array {
    return [
        'submit_label'    => 'Submit',
        'success_message' => 'Thank you! Your submission has been received.',
        'success_message_case' => 'preserve',
        'success_detail_template' => '',
        'success_detail_field' => '',
        'submission_proof_enabled' => '0',
        'submission_proof_format' => 'png',
        'recaptcha'       => '0',
        'rate_max'        => 10,
        'rate_window'     => 3600,
        'min_fill_seconds'=> 2,
        'open_at_utc'     => '',
        'close_at_utc'    => '',
        'notify_email'    => '',
        'confirmation_email_field' => '',
        'reply_to_email_field' => '',
        'workflow_statuses' => ['submitted', 'reviewing', 'accepted', 'rejected', 'archived'],
        'translations' => [],
        'show_total'      => '0',
        'total_label'     => 'Total',
        'currency_code'   => 'USD',
        'columns'         => [],
        'accent'          => 'green',
        'unsafe_code_enabled' => false,
    ];
}

function fb_form_settings(array $form): array {
    $raw = json_decode((string)($form['settings_json'] ?? ''), true);
    $s = array_merge(fb_default_settings(), is_array($raw) ? $raw : []);
    $s['columns'] = is_array($s['columns'] ?? null) ? array_values(array_map('strval', $s['columns'])) : [];
    $s['rate_max'] = max(1, min(10000, (int)$s['rate_max']));
    $s['rate_window'] = max(60, min(604800, (int)$s['rate_window']));
    $s['min_fill_seconds'] = max(0, min(30, (int)($s['min_fill_seconds'] ?? 2)));
    foreach (['open_at_utc', 'close_at_utc'] as $scheduleKey) {
        $s[$scheduleKey] = is_string($s[$scheduleKey] ?? null) ? trim($s[$scheduleKey]) : '';
    }
    $s['success_message_case'] = in_array(($s['success_message_case'] ?? ''), ['preserve', 'upper'], true) ? $s['success_message_case'] : 'preserve';
    $s['success_detail_template'] = is_string($s['success_detail_template'] ?? null) ? trim(mb_substr($s['success_detail_template'], 0, 2000)) : '';
    $s['success_detail_field'] = is_string($s['success_detail_field'] ?? null) && preg_match('/\A[a-z0-9][a-z0-9_]{0,79}\z/', $s['success_detail_field']) === 1 ? $s['success_detail_field'] : '';
    $s['submission_proof_enabled'] = ($s['submission_proof_enabled'] ?? '0') === '1' ? '1' : '0';
    $s['submission_proof_format'] = in_array(($s['submission_proof_format'] ?? ''), ['png', 'pdf'], true) ? $s['submission_proof_format'] : 'png';
    $statuses = array_values(array_unique(array_filter(array_map('strval', (array)($s['workflow_statuses'] ?? [])), static fn(string $v): bool => preg_match('/\A[a-z][a-z0-9_-]{0,39}\z/', $v) === 1)));
    $s['workflow_statuses'] = $statuses ?: ['submitted', 'reviewing', 'accepted', 'rejected', 'archived'];
    if (!in_array('submitted', $s['workflow_statuses'], true)) array_unshift($s['workflow_statuses'], 'submitted');
    return $s;
}

function fb_schedule_parse_utc(mixed $value): ?DateTimeImmutable {
    if (!is_string($value) || trim($value) === '') return null;
    $value = trim($value);
    $date = function_exists('app_parse_utc_mysql')
        ? app_parse_utc_mysql($value)
        : DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $value, new DateTimeZone('UTC'));
    return $date instanceof DateTimeImmutable && $date->format('Y-m-d H:i:s') === $value
        ? $date->setTimezone(new DateTimeZone('UTC'))
        : null;
}

function fb_schedule_local_to_utc(mixed $value): ?string {
    if (!is_string($value) || trim($value) === '') return null;
    $value = trim($value);
    $date = function_exists('app_parse_site_datetime_local')
        ? app_parse_site_datetime_local($value)
        : DateTimeImmutable::createFromFormat('!Y-m-d\TH:i', $value, new DateTimeZone(date_default_timezone_get()));
    if (!$date instanceof DateTimeImmutable || $date->format('Y-m-d\TH:i') !== $value) return null;
    return function_exists('app_site_datetime_to_utc_mysql')
        ? app_site_datetime_to_utc_mysql($date)
        : $date->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
}

function fb_legacy_close_form_date_to_utc(mixed $value): ?string {
    if (!is_string($value) || preg_match('/\A\d{4}-\d{2}-\d{2}\z/', $value) !== 1) return null;
    $local = function_exists('app_parse_site_datetime_local')
        ? app_parse_site_datetime_local($value . 'T00:00')
        : DateTimeImmutable::createFromFormat('!Y-m-d\TH:i', $value . 'T00:00', new DateTimeZone(date_default_timezone_get()));
    if (!$local instanceof DateTimeImmutable || $local->format('Y-m-d\TH:i') !== $value . 'T00:00') return null;
    $nextDay = $local->modify('+1 day');
    return function_exists('app_site_datetime_to_utc_mysql')
        ? app_site_datetime_to_utc_mysql($nextDay)
        : $nextDay->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
}

function fb_schedule_input_value(mixed $value): string {
    $date = fb_schedule_parse_utc($value);
    if (!$date) return '';
    $date = function_exists('app_timezone') ? $date->setTimezone(app_timezone()) : $date;
    return $date->format('Y-m-d\TH:i');
}

function fb_schedule_display_value(mixed $value): string {
    $date = fb_schedule_parse_utc($value);
    if (!$date) return '';
    $date = function_exists('app_timezone') ? $date->setTimezone(app_timezone()) : $date;
    return $date->format('d-m-Y H:i');
}

function fb_form_schedule_status(array $settings, ?DateTimeImmutable $now = null): string {
    $openRaw = trim((string)($settings['open_at_utc'] ?? ''));
    $closeRaw = trim((string)($settings['close_at_utc'] ?? ''));
    $open = fb_schedule_parse_utc($openRaw);
    $close = fb_schedule_parse_utc($closeRaw);
    if (($openRaw !== '' && !$open) || ($closeRaw !== '' && !$close)) return 'invalid';
    if ($open && $close && $open >= $close) return 'invalid';
    $now ??= function_exists('app_now_utc') ? app_now_utc() : new DateTimeImmutable('now', new DateTimeZone('UTC'));
    if ($open && $now < $open) return 'not_open';
    if ($close && $now >= $close) return 'closed';
    return 'open';
}

function fb_form_schedule_message(array $settings, string $status, bool $manualClosed = false): string {
    if ($status === 'not_open') return fb_message($settings, 'form_not_open', ['datetime' => fb_schedule_display_value($settings['open_at_utc'] ?? '')]);
    if ($status === 'closed') {
        if ($manualClosed) return fb_message($settings, 'form_unavailable');
        $closedAt = fb_schedule_display_value($settings['close_at_utc'] ?? '');
        return $closedAt !== '' ? fb_message($settings, 'form_closed', ['datetime' => $closedAt]) : fb_message($settings, 'form_unavailable');
    }
    return fb_message($settings, 'form_unavailable');
}

function fb_form_effective_status(array $form, ?DateTimeImmutable $now = null): string {
    $status = (string)($form['status'] ?? 'draft');
    if ($status !== 'active') return $status;
    return fb_form_schedule_status(fb_form_settings($form), $now) === 'closed' ? 'closed' : 'active';
}

function fb_success_value_field(array $fields, string $key): ?array {
    if ($key === '') return null;
    $types = fb_field_types();
    foreach ($fields as $field) {
        $fieldKey = (string)($field['field_key'] ?? $field['key'] ?? '');
        $type = (string)($field['type'] ?? '');
        $hidden = !empty($field['is_hidden'] ?? $field['hidden'] ?? false);
        if ($fieldKey === $key && !$hidden && !empty($types[$type]['input']) && empty($types[$type]['file'])) return $field;
    }
    return null;
}

function fb_success_value_text(array $field, mixed $value): string {
    if (in_array((string)($field['type'] ?? ''), ['select', 'radio', 'checkbox'], true)) {
        $options = array_key_exists('options_json', $field)
            ? fb_field_options($field)
            : (is_array($field['options'] ?? null) ? $field['options'] : []);
        $labels = [];
        foreach ($options as $option) if (is_array($option) && is_scalar($option['value'] ?? null)) $labels[(string)$option['value']] = (string)($option['label'] ?? $option['value']);
        if (is_array($value)) $value = implode(', ', array_map(static fn(mixed $item): string => $labels[(string)$item] ?? (string)$item, $value));
        elseif (is_scalar($value)) $value = $labels[(string)$value] ?? (string)$value;
    } elseif ((string)($field['type'] ?? '') === 'country' && is_string($value) && ($country = fb_country($value)) !== null) {
        $value = (string)$country['name'];
    } elseif (is_array($value)) {
        $value = implode(', ', array_map('strval', $value));
    }
    if (!is_scalar($value)) return '';
    $text = preg_replace('/[\x00-\x1F\x7F]+/u', ' ', (string)$value);
    $text = is_string($text) ? preg_replace('/\s+/u', ' ', $text) : '';
    return trim(mb_substr(is_string($text) ? $text : '', 0, 500));
}

function fb_success_notification_template(array $settings): string {
    $legacy = trim((string)($settings['success_detail_template'] ?? ''));
    return $legacy !== '' ? $legacy : (string)($settings['success_message'] ?? '');
}

function fb_success_notification_text(string $template, string $label, string $value, string $letterCase = 'preserve'): string {
    $message = str_replace(['{label}', '{value}'], [$label, $value], mb_substr($template, 0, 4000));
    if ($letterCase === 'upper') $message = mb_strtoupper($message, 'UTF-8');
    return trim(mb_substr($message, 0, 4000));
}

function fb_form_access(array $form): array {
    $raw = json_decode((string)($form['access_json'] ?? ''), true);
    if (!is_array($raw)) $raw = [];
    $submissions = is_array($raw['submissions'] ?? null) ? $raw['submissions'] : [];
    return [
        'roles' => array_values(array_filter(array_map('strval', (array)($raw['roles'] ?? [])))),
        'users' => array_values(array_filter(array_map('intval', (array)($raw['users'] ?? [])))),
        'owner' => (int)($raw['owner'] ?? ($form['created_by'] ?? 0)),
        'submissions' => [
            'roles' => array_values(array_filter(array_map('strval', (array)($submissions['roles'] ?? [])))),
            'users' => array_values(array_filter(array_map('intval', (array)($submissions['users'] ?? [])))),
        ],
    ];
}

function fb_user_role_slugs(PDO $pdo, int $uid): array {
    if ($uid <= 0) return [];
    if (function_exists('authorization_actor')) {
        $actor = authorization_actor($pdo, $uid);
        if ($actor === null) return [];
        return array_values(array_unique(array_filter(array_map(
            static fn(array $role): string => strtolower(trim((string)($role['slug'] ?? ''))),
            (array)$actor['roles']
        ))));
    }
    $legacy = function_exists('current_user_role') ? current_user_role($pdo) : null;
    return is_string($legacy) && $legacy !== '' ? [$legacy] : [];
}

function fb_form_access_granted(array $form, int $uid, bool $canManageAny, array $roleSlugs): bool {
    if ($uid <= 0) return false;
    if ($canManageAny) return true;
    $access = fb_form_access($form);
    if ($access['owner'] > 0 && $access['owner'] === $uid) return true;
    if (array_intersect($roleSlugs, $access['roles']) !== []) return true;
    return in_array($uid, $access['users'], true);
}

function fb_can_access_form(PDO $pdo, array $form, ?int $uid = null): bool {
    $uid = $uid ?? (function_exists('current_user_id') ? (int)current_user_id() : 0);
    if ($uid <= 0 || !function_exists('user_can')
        || !user_can($pdo, $uid, 'plugin.form-builder.workspace.access')) return false;
    return fb_form_access_granted(
        $form,
        $uid,
        user_can($pdo, $uid, 'plugin.form-builder.forms.manage-any'),
        fb_user_role_slugs($pdo, $uid)
    );
}

function fb_can_view_submissions(PDO $pdo, array $form, ?int $uid = null): bool {
    $uid = $uid ?? (function_exists('current_user_id') ? (int)current_user_id() : 0);
    if ($uid <= 0 || !function_exists('user_can')
        || !user_can($pdo, $uid, 'plugin.form-builder.workspace.access')) return false;
    $acc = fb_form_access($form);
    if ($acc['owner'] > 0 && $acc['owner'] === $uid) return true;
    if (user_can($pdo, $uid, 'plugin.form-builder.submissions.manage') && fb_can_access_form($pdo, $form, $uid)) return true;
    if (array_intersect(fb_user_role_slugs($pdo, $uid), $acc['submissions']['roles']) !== []) return true;
    return in_array($uid, $acc['submissions']['users'], true);
}

function fb_can_manage_submissions(PDO $pdo, array $form, ?int $uid = null): bool {
    $uid = $uid ?? (function_exists('current_user_id') ? (int)current_user_id() : 0);
    return $uid > 0 && function_exists('user_can')
        && user_can($pdo, $uid, 'plugin.form-builder.submissions.manage')
        && fb_can_access_form($pdo, $form, $uid);
}

function fb_render_embed(PDO $pdo, string $slug): string {
    $form = fb_get_form_by_slug($pdo, $slug);
    if ($form !== null && empty($form['deleted_at']) && in_array(($form['status'] ?? ''), ['active', 'closed'], true)) return fb_render_form($pdo, $form);

    $uid = function_exists('current_user_id') ? (int)current_user_id() : 0;
    $canInspect = $uid > 0 && function_exists('user_can')
        && user_can($pdo, $uid, 'plugin.form-builder.workspace.access')
        && ($form !== null
            ? fb_can_access_form($pdo, $form, $uid)
            : user_can($pdo, $uid, 'plugin.form-builder.forms.manage-any'));
    if (!$canInspect) return '<!-- form unavailable -->';

    $status = $form !== null && !empty($form['deleted_at']) ? 'trashed' : (string)($form['status'] ?? 'missing');
    $translate = static fn(string $text): string => function_exists('__') ? (string)__($text) : $text;
    $label = match ($status) {
        'draft' => $translate('Form Draft'),
        'closed' => $translate('Form Closed'),
        'archived' => $translate('Form Archived'),
        'trashed' => $translate('Form Trashed'),
        default => $translate('Form Not Found'),
    };
    $message = match ($status) {
        'draft' => $translate('Activate this form to display it to visitors.'),
        'closed' => $translate('Reopen this form from Form Settings when it should accept submissions again.'),
        'archived' => $translate('Reactivate this form as a draft or duplicate it before embedding it.'),
        'trashed' => $translate('Restore this form from the Bin before embedding it.'),
        default => $translate('Check that the shortcode slug exactly matches an existing form.'),
    };
    $title = $form !== null ? trim((string)($form['title'] ?? '')) : '';
    $detail = $title !== '' ? ' "' . $title . '"' : '';

    return '<div class="fb-embed-status fb-embed-status--' . htmlspecialchars($status, ENT_QUOTES, 'UTF-8')
        . '" role="note"><strong>' . htmlspecialchars((string)$label, ENT_QUOTES, 'UTF-8') . '</strong><span>'
        . htmlspecialchars($detail . ' ' . $message, ENT_QUOTES, 'UTF-8') . '</span></div>';
}

// All forms available for one workspace capability (PHP-filtered; form counts are small).
// Trashed forms (deleted_at) are always excluded — they live in the Bin.
function fb_accessible_forms(PDO $pdo, string $statusFilter = "status IN ('active','closed','draft')", string $capability = 'workspace'): array {
    $rows = $pdo->query("SELECT * FROM `fb_forms` WHERE {$statusFilter} AND deleted_at IS NULL ORDER BY updated_at DESC, id DESC")->fetchAll(PDO::FETCH_ASSOC);
    $rows = is_array($rows) ? $rows : [];
    $uid = function_exists('current_user_id') ? (int)current_user_id() : 0;
    return array_values(array_filter($rows, static function ($form) use ($pdo, $uid, $capability): bool {
        $canEdit = fb_can_access_form($pdo, $form, $uid);
        $canViewSubmissions = fb_can_view_submissions($pdo, $form, $uid);
        return match ($capability) {
            'edit' => $canEdit,
            'submissions' => $canViewSubmissions,
            default => $canEdit || $canViewSubmissions,
        };
    }));
}

// ---------------- Form lifecycle and Bin ----------------
function fb_transition_form_status_already_locked(PDO $pdo, int $formId, array $from, string $to, string $errorMessage): void {
    $statuses = ['draft', 'active', 'closed', 'archived'];
    if ($formId < 1 || $from === [] || array_diff($from, $statuses) !== [] || !in_array($to, $statuses, true)) {
        throw new InvalidArgumentException('Invalid form status transition.');
    }
    $pdo->beginTransaction();
    try {
        $select = $pdo->prepare('SELECT status,deleted_at FROM fb_forms WHERE id=? FOR UPDATE');
        $select->execute([$formId]);
        $current = $select->fetch(PDO::FETCH_ASSOC);
        if (!is_array($current) || $current['deleted_at'] !== null || !in_array((string)$current['status'], $from, true)) {
            throw new UnexpectedValueException($errorMessage);
        }
        $before = fb_visual_canonical_definition($pdo, $formId);
        $update = $pdo->prepare('UPDATE fb_forms SET status=?,updated_at=NOW() WHERE id=?');
        $update->execute([$to, $formId]);
        if ($update->rowCount() !== 1) throw new UnexpectedValueException($errorMessage);
        $after = fb_visual_canonical_definition($pdo, $formId);
        $actorId = function_exists('current_user_id') ? (int)current_user_id() : null;
        fb_visual_sync_availability_draft_already_locked($pdo, $formId, $before, $after, $actorId ?: null);
        $pdo->commit();
    } catch (Throwable $error) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $error;
    }
}

function fb_archive_form(PDO $pdo, array $form): void {
    $fid = (int)$form['id'];
    $mutationLock = fb_acquire_form_mutation_lock($pdo, $fid);
    try {
        fb_transition_form_status_already_locked($pdo, $fid, ['active', 'closed', 'draft'], 'archived', 'Form changed before it could be archived.');
    } finally {
        fb_release_form_mutation_lock($pdo, $mutationLock);
    }
}

function fb_reactivate_form_as_draft(PDO $pdo, array $form): void {
    $fid = (int)$form['id'];
    $mutationLock = fb_acquire_form_mutation_lock($pdo, $fid);
    try {
        fb_transition_form_status_already_locked($pdo, $fid, ['archived'], 'draft', 'Form changed before it could be reactivated.');
    } finally {
        fb_release_form_mutation_lock($pdo, $mutationLock);
    }
}

// Move a form to the Bin. Slug is suffixed so it can be reused and restored later.
function fb_trash_form(PDO $pdo, array $form): void {
    $fid = (int)$form['id'];
    $mutationLock = fb_acquire_form_mutation_lock($pdo, $fid);
    try {
        $current = fb_get_form($pdo, $fid);
        if ($current === null || !empty($current['deleted_at'])) throw new UnexpectedValueException('Form changed before it could be moved to the Bin.');
        $trashedSlug = substr((string)$current['slug'], 0, 60) . '--trash-' . $fid;
        $update = $pdo->prepare('UPDATE `fb_forms` SET deleted_at = NOW(), slug = ? WHERE id = ? AND deleted_at IS NULL');
        $update->execute([$trashedSlug, $fid]);
        if ($update->rowCount() !== 1) throw new UnexpectedValueException('Form changed before it could be moved to the Bin.');
    } finally {
        fb_release_form_mutation_lock($pdo, $mutationLock);
    }
}

// Restore a trashed form. Original slug is recovered if still free.
function fb_restore_form(PDO $pdo, array $form): void {
    $fid = (int)$form['id'];
    $mutationLock = fb_acquire_form_mutation_lock($pdo, $fid);
    $recaptchaLock = null;
    try {
        $current = fb_get_form($pdo, $fid);
        if ($current === null || empty($current['deleted_at'])) throw new UnexpectedValueException('Form changed before it could be restored.');
        $base = (string)preg_replace('/--trash-\d+$/', '', (string)$current['slug']);
        if ($base === '') $base = 'form-' . $fid;
        $slug = $base;
        $i = 2;
        $chk = $pdo->prepare('SELECT id FROM `fb_forms` WHERE slug = ? AND id != ? LIMIT 1');
        while (true) {
            $chk->execute([$slug, $fid]);
            if ($chk->fetchColumn() === false) break;
            $slug = $base . '-' . $i++;
        }
        $restoreStatus = (string)$current['status'];
        $restoreSettings = fb_form_settings($current);
        if ($restoreStatus === 'active' && $restoreSettings['recaptcha'] === '1') {
            $recaptchaLock = fb_acquire_recaptcha_config_lock($pdo);
            if (!fb_recaptcha_configured($pdo, true)) $restoreStatus = 'draft';
        }
        $update = $pdo->prepare('UPDATE `fb_forms` SET deleted_at = NULL, slug = ?, status = ?, updated_at = NOW() WHERE id = ? AND deleted_at IS NOT NULL');
        $update->execute([$slug, $restoreStatus, $fid]);
        if ($update->rowCount() !== 1) throw new UnexpectedValueException('Form changed before it could be restored.');
    } finally {
        if ($recaptchaLock !== null) fb_release_recaptcha_config_lock($pdo, $recaptchaLock);
        fb_release_form_mutation_lock($pdo, $mutationLock);
    }
}

// Hard delete a form: submissions, uploaded files, visual draft, fields, and the form itself.
function fb_hard_delete_form(PDO $pdo, array $form): void {
    $fid = (int)$form['id'];
    $mutationLock = fb_acquire_form_mutation_lock($pdo, $fid);
    try {
        $current = fb_get_form($pdo, $fid);
        if ($current === null || (!empty($current['deleted_at'])) !== (!empty($form['deleted_at']))) throw new UnexpectedValueException('Form changed before it could be deleted.');
        $subs = $pdo->prepare('SELECT files_json FROM `fb_submissions` WHERE form_id = ?');
        $subs->execute([$fid]);
        $root = fb_files_base_dir($current);
        while ($r = $subs->fetch(PDO::FETCH_ASSOC)) {
            $fj = json_decode((string)($r['files_json'] ?? ''), true);
            if (is_array($fj)) foreach ($fj as $metadata) foreach (fb_normalize_stored_attachments($metadata) as $info) {
                if (!is_array($info)) throw new RuntimeException('Refusing invalid private attachment metadata.');
                $rel = (string)($info['stored'] ?? '');
                $path = function_exists('fb_contained_path') ? fb_contained_path($root, $rel, true) : null;
                if ($rel !== '' && ($path === null || !str_starts_with($rel, $fid . '/'))) throw new RuntimeException('Refusing unsafe private attachment path.');
            }
        }
        $pendingStorage = null;
        $formStorage = $root . '/' . $fid;
        if (is_dir($formStorage)) {
            if (is_link($formStorage) || realpath($formStorage) !== $formStorage) throw new RuntimeException('Refusing unsafe form storage directory.');
            $trash = fb_ensure_storage_directory($root, ['.trash']);
            $pendingStorage = $trash . '/pending-' . $fid . '-' . bin2hex(random_bytes(8));
            if (!rename($formStorage, $pendingStorage)) throw new RuntimeException('Unable to stage Form Builder storage cleanup.');
        }
        $pdo->beginTransaction();
        try {
            $pdo->prepare('DELETE FROM `fb_submissions` WHERE form_id = ?')->execute([$fid]);
            $pdo->prepare('DELETE FROM `fb_builder_drafts` WHERE form_id = ?')->execute([$fid]);
            $pdo->prepare('DELETE FROM `fb_fields` WHERE form_id = ?')->execute([$fid]);
            $pdo->prepare('DELETE FROM `fb_forms` WHERE id = ?')->execute([$fid]);
            $pdo->commit();
        } catch (Throwable $error) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            if ($pendingStorage !== null && is_dir($pendingStorage) && !file_exists($formStorage) && !rename($pendingStorage, $formStorage)) {
                error_log('[form-builder] unable to restore pending form storage after rollback: ' . $pendingStorage);
            }
            throw $error;
        }
        if ($pendingStorage !== null && is_dir($pendingStorage)) {
            $readyStorage = dirname($pendingStorage) . '/ready-' . $fid . '-' . substr($pendingStorage, -16);
            if (!rename($pendingStorage, $readyStorage)) {
                error_log('[form-builder] storage cleanup remains pending: ' . $pendingStorage);
            } else try {
                fb_remove_storage_tree($readyStorage);
            } catch (Throwable $error) {
                error_log('[form-builder] deferred storage cleanup failed: ' . $error->getMessage());
            }
        }
    } finally {
        fb_release_form_mutation_lock($pdo, $mutationLock);
    }
}

// ---------------- Pricing ----------------
function fb_format_currency(int $amount, string $currency): string {
    $currency = preg_match('/\A[A-Z]{3}\z/', $currency) === 1 ? $currency : 'USD';
    return $currency . ' ' . number_format($amount, 0, '.', ',');
}

// Sum of prices for all selected option values (select/radio single, checkbox multi).
function fb_compute_total(array $fields, array $data): int {
    $total = 0;
    foreach ($fields as $f) {
        if (!empty($f['is_hidden'])) continue;
        $type = (string)$f['type'];
        if (!in_array($type, ['select', 'radio', 'checkbox'], true)) continue;
        $priceMap = [];
        foreach (fb_field_options($f) as $o) $priceMap[$o['value']] = $o['price'];
        $val = $data[$f['field_key']] ?? null;
        if (is_array($val)) {
            foreach ($val as $v) $total += $priceMap[(string)$v] ?? 0;
        } elseif ($val !== null && $val !== '') {
            $total += $priceMap[(string)$val] ?? 0;
        }
    }
    return $total;
}

// ---------------- Validation engine ----------------
function fb_normalize_international_phone(string $value, string $countryCode): ?string {
    $country = fb_country($countryCode);
    $dial = (string)($country['dial'] ?? '');
    if ($country === null || preg_match('/\A[0-9+()\-.\s]+\z/', $value) !== 1) return null;

    $compact = preg_replace('/[()\-.\s]/', '', trim($value)) ?? '';
    if (str_starts_with($compact, '00')) $compact = '+' . substr($compact, 2);
    if (str_starts_with($compact, '+')) {
        $digits = substr($compact, 1);
        if (!ctype_digit($digits) || ($dial !== '' && !str_starts_with($digits, $dial))) return null;
    } else {
        if ($dial === '' || !ctype_digit($compact)) return null;
        $prefix = (string)($country['prefix'] ?? '');
        if ($prefix !== '' && str_starts_with($compact, $prefix)) {
            $stripPrefix = $dial !== '1' || $prefix !== '1' || strlen($compact) === 11;
            if ($stripPrefix) $compact = substr($compact, strlen($prefix));
        }
        $digits = $dial . $compact;
    }
    if (preg_match('/\A[1-9][0-9]{6,14}\z/', $digits) !== 1) return null;
    return '+' . $digits;
}

// Returns [data(array key=>value), fileErrors]. Files validated; moving happens in submit.php.
function fb_validate_submission(array $fields, array $post, array $files, array $settings = []): array {
    $types = fb_field_types();
    $data = [];
    $errors = [];

    if (fb_count_uploaded_files($files) > FB_UPLOAD_MAX_TOTAL_FILES) $errors[] = fb_message($settings, 'too_many_uploads');
    $declaredCounts = $post['fb_upload_count'] ?? null;
    if ($declaredCounts !== null && !is_array($declaredCounts)) $errors[] = fb_message($settings, 'invalid_request');

    foreach ($fields as $f) {
        $type = (string)$f['type'];
        $meta = $types[$type] ?? null;
        if ($meta === null || empty($meta['input']) || !empty($f['is_hidden'])) continue;
        $key = (string)$f['field_key'];
        $label = (string)($f['label'] !== '' ? $f['label'] : $key);
        $required = !empty($f['required']);
        $valid = fb_field_validation($f);

        if (!empty($meta['file'])) {
            $normalizedFiles = fb_normalize_uploaded_files($files[$key] ?? null);
            $maxFiles = fb_upload_max_files($f);
            if ($required && $normalizedFiles === []) $errors[] = fb_message($settings, 'required', ['field'=>$label]);
            if (count($normalizedFiles) > $maxFiles) $errors[] = fb_message($settings, 'too_many_files', ['field'=>$label,'max'=>$maxFiles]);
            if (is_array($declaredCounts) && array_key_exists($key, $declaredCounts)) {
                $declared = $declaredCounts[$key];
                if (!is_string($declared) || preg_match('/\A\d+\z/', $declared) !== 1 || (int)$declared !== count($normalizedFiles)) {
                    $errors[] = fb_message($settings, 'upload_count_mismatch', ['field'=>$label]);
                }
            }
            foreach ($normalizedFiles as $file) {
                $err = fb_validate_file($f, is_array($file) ? $file : null, $settings);
                if ($err !== null) $errors[] = $err;
            }
            continue;
        }

        $isMulti = !empty($meta['multi']);
        $raw = $post[$key] ?? ($isMulti ? [] : '');

        if ($isMulti) {
            $vals = is_array($raw) && count($raw) <= 100 ? array_values(array_filter(array_map(static fn($v): string => is_scalar($v) ? mb_substr(trim((string)$v), 0, 1000) : '', $raw), static fn($v) => $v !== '')) : [];
            if ($required && !$vals) { $errors[] = fb_message($settings, 'required', ['field'=>$label]); continue; }
            $allowed = array_column(fb_field_options($f), 'value');
            foreach ($vals as $v) {
                if (!in_array($v, $allowed, true)) { $errors[] = fb_message($settings, 'invalid_option', ['field'=>$label]); break; }
            }
            $data[$key] = $vals;
            continue;
        }

        $value = is_string($raw) && strlen($raw) <= 65536 ? trim($raw) : '';
        if (!is_string($raw) || strlen((string)$raw) > 65536) { $errors[] = fb_message($settings, 'invalid_input', ['field'=>$label]); continue; }
        if ($required && $value === '') { $errors[] = fb_message($settings, 'required', ['field'=>$label]); continue; }
        if ($value === '') { $data[$key] = ''; continue; }
        $enteredValue = $value;

        switch ($type) {
            case 'email':
                if (!filter_var($value, FILTER_VALIDATE_EMAIL)) $errors[] = fb_message($settings, 'invalid_email', ['field'=>$label]);
                break;
            case 'tel':
                if (!preg_match('/^[0-9+()\-.\s]{6,25}$/', $value)) $errors[] = fb_message($settings, 'invalid_phone', ['field'=>$label]);
                break;
            case 'country':
                $value = strtoupper($value);
                if (fb_country($value) === null) $errors[] = fb_message($settings, 'invalid_country', ['field'=>$label]);
                break;
            case 'intl_phone':
                $fieldSettings = fb_field_settings($f);
                $countryKey = (string)($fieldSettings['country_field'] ?? '');
                $countryValue = is_string($post[$countryKey] ?? null) ? strtoupper(trim($post[$countryKey])) : '';
                $normalizedPhone = fb_normalize_international_phone($value, $countryValue);
                if ($normalizedPhone === null) $errors[] = fb_message($settings, 'invalid_phone', ['field'=>$label]);
                else $value = $normalizedPhone;
                break;
            case 'number':
                if (!is_numeric($value)) { $errors[] = fb_message($settings, 'invalid_number', ['field'=>$label]); break; }
                if (isset($valid['min']) && $valid['min'] !== '' && (float)$value < (float)$valid['min']) $errors[] = fb_message($settings, 'number_min', ['field'=>$label,'min'=>$valid['min']]);
                if (isset($valid['max']) && $valid['max'] !== '' && (float)$value > (float)$valid['max']) $errors[] = fb_message($settings, 'number_max', ['field'=>$label,'max'=>$valid['max']]);
                break;
            case 'date':
                $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value);
                $dateErrors = DateTimeImmutable::getLastErrors();
                $validDate = $date !== false && ($dateErrors === false || ($dateErrors['warning_count'] === 0 && $dateErrors['error_count'] === 0)) && $date->format('Y-m-d') === $value;
                if (!$validDate) $errors[] = fb_message($settings, 'invalid_date', ['field'=>$label]);
                else {
                    if (isset($valid['min']) && $valid['min'] !== '' && $value < $valid['min']) $errors[] = fb_message($settings, 'date_min', ['field'=>$label,'min'=>$valid['min']]);
                    if (isset($valid['max']) && $valid['max'] !== '' && $value > $valid['max']) $errors[] = fb_message($settings, 'date_max', ['field'=>$label,'max'=>$valid['max']]);
                }
                break;
            case 'select':
            case 'radio':
                $allowed = array_column(fb_field_options($f), 'value');
                if (!in_array($value, $allowed, true)) $errors[] = fb_message($settings, 'invalid_option', ['field'=>$label]);
                break;
        }
        $pattern = is_string($valid['pattern'] ?? null) && strlen($valid['pattern']) <= 500 ? $valid['pattern'] : '';
        $validationValue = $type === 'intl_phone' ? $enteredValue : $value;
        if ($pattern !== '' && @preg_match('/(*LIMIT_MATCH=100000)(*LIMIT_RECURSION=1000)' . str_replace('/', '\/', $pattern) . '/', $validationValue) !== 1) {
            $errors[] = fb_message($settings, 'invalid_format', ['field'=>$label]);
        }
        if (!empty($valid['maxlength']) && mb_strlen($validationValue) > (int)$valid['maxlength']) {
            $errors[] = fb_message($settings, 'too_long', ['field'=>$label,'max'=>(int)$valid['maxlength']]);
        }
        $data[$key] = $value;
    }
    $labels = [];
    foreach ($fields as $candidate) $labels[(string)$candidate['field_key']] = (string)($candidate['label'] ?: $candidate['field_key']);
    foreach ($fields as $field) {
        if ((string)$field['type'] !== 'date') continue;
        $validation = fb_field_validation($field);
        $other = (string)($validation['after_field'] ?? '');
        if ($other !== '' && !empty($data[$field['field_key']]) && !empty($data[$other]) && $data[$field['field_key']] <= $data[$other]) {
            $errors[] = fb_message($settings, 'date_after', ['field'=>$labels[$field['field_key']] ?? $field['field_key'],'other'=>$labels[$other] ?? $other]);
        }
        $other = (string)($validation['before_field'] ?? '');
        if ($other !== '' && !empty($data[$field['field_key']]) && !empty($data[$other]) && $data[$field['field_key']] >= $data[$other]) {
            $errors[] = fb_message($settings, 'date_before', ['field'=>$labels[$field['field_key']] ?? $field['field_key'],'other'=>$labels[$other] ?? $other]);
        }
    }
    return [$data, $errors];
}

function fb_validate_file(array $field, ?array $file, array $settings = []): ?string {
    $label = (string)($field['label'] !== '' ? $field['label'] : $field['field_key']);
    $required = !empty($field['required']);
    $valid = fb_field_validation($field);
    $policy = fb_upload_policy($field);
    $isImage = $policy['image'];
    $maxBytes = $policy['max_bytes'];
    $exts = $policy['exts'];

    if (!is_array($file) || (int)($file['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
        return $required ? fb_message($settings, 'required', ['field'=>$label]) : null;
    }
    if ((int)$file['error'] !== UPLOAD_ERR_OK) return fb_message($settings, 'upload_failed', ['field'=>$label]);
    $tmp = (string)($file['tmp_name'] ?? '');
    if ($tmp === '' || !is_uploaded_file($tmp)) return fb_message($settings, 'upload_invalid', ['field'=>$label]);
    $size = (int)($file['size'] ?? 0);
    if ($size <= 0 || $size > $maxBytes) {
        return fb_message($settings, 'file_too_large_server', ['field'=>$label,'size'=>round($maxBytes / 1048576, 1)]);
    }
    $orig = basename((string)($file['name'] ?? 'file'));
    $ext = strtolower(pathinfo($orig, PATHINFO_EXTENSION));
    if (!in_array($ext, array_map('strtolower', $exts), true)) {
        return fb_message($settings, 'extension_not_allowed', ['field'=>$label,'extension'=>$ext]);
    }
    $mimeByExtension = [
        'jpg' => ['image/jpeg'], 'jpeg' => ['image/jpeg'], 'png' => ['image/png'], 'webp' => ['image/webp'],
        'pdf' => ['application/pdf'],
    ];
    $finfo = new finfo(FILEINFO_MIME_TYPE);
    $mime = (string)$finfo->file($tmp);
    if (!isset($mimeByExtension[$ext]) || !in_array($mime, $mimeByExtension[$ext], true)) return fb_message($settings, 'mime_mismatch', ['field'=>$label]);
    $perExtension = is_array($valid['max_bytes_by_ext'] ?? null) ? $valid['max_bytes_by_ext'] : [];
    if (isset($perExtension[$ext]) && $size > max(1, min($maxBytes, (int)$perExtension[$ext]))) return fb_message($settings, 'extension_size', ['field'=>$label,'extension'=>$ext]);
    if ($isImage && function_exists('getimagesize') && @getimagesize($tmp) === false) {
        return fb_message($settings, 'invalid_image', ['field'=>$label]);
    }
    return null;
}

function fb_search_blob(array $fields, array $data): string {
    $types = fb_field_types();
    $parts = [];
    foreach ($fields as $f) {
        $key = (string)$f['field_key'];
        $meta = $types[(string)$f['type']] ?? null;
        if ($meta === null || !empty($meta['display']) || !empty($meta['file'])) continue;
        $v = $data[$key] ?? null;
        if (is_array($v)) $parts[] = implode(' ', $v);
        elseif (is_scalar($v)) $parts[] = (string)$v;
    }
    return mb_substr(implode(' | ', $parts), 0, 60000);
}

// Storage dir for a form's uploads (outside web root): private_files/form-builder/{formId}/YYYY/MM
// Base dir for a form's uploads (outside web root). Filterable so other plugins
// can relocate storage (e.g. another disk/S3 bridge) without patching the CMS core:
//   add_filter('fb_files_base_dir', fn($base, $form) => '/mnt/private/form-builder');
function fb_project_root(): string {
    $configured = defined('PLUGIN_PATH') ? (string)PLUGIN_PATH : '';
    $plugins = $configured !== '' ? realpath($configured) : false;
    if ($plugins === false) {
        $plugins = realpath(dirname(__DIR__));
        $pluginDirectory = realpath(__DIR__);
        if ($plugins === false || basename($plugins) !== 'plugins' || $pluginDirectory === false || dirname($pluginDirectory) !== $plugins) throw new RuntimeException('Cannot resolve the Jyavani plugin directory.');
    }
    if (!is_dir($plugins) || ($configured !== '' && is_link($configured))) throw new RuntimeException('Unsafe Jyavani plugin directory.');
    $root = realpath(dirname($plugins));
    if ($root === false || $root === DIRECTORY_SEPARATOR) throw new RuntimeException('Cannot resolve the Jyavani project root.');
    return $root;
}

function fb_normalize_storage_base(string $path): string {
    if ($path === '' || $path[0] !== DIRECTORY_SEPARATOR || str_contains($path, "\0") || str_contains($path, '\\') || basename($path) !== 'form-builder') {
        throw new RuntimeException('Form Builder storage must be an absolute dedicated form-builder directory.');
    }
    $parent = realpath(dirname($path));
    if ($parent === false || $parent === DIRECTORY_SEPARATOR || is_link(dirname($path))) throw new RuntimeException('Unsafe Form Builder storage parent.');
    $normalized = $parent . DIRECTORY_SEPARATOR . 'form-builder';
    if (file_exists($normalized)) {
        $real = realpath($normalized);
        if ($real === false || $real !== $normalized || !is_dir($real) || is_link($normalized)) throw new RuntimeException('Unsafe Form Builder storage directory.');
    }
    return $normalized;
}

function fb_storage_base_candidate(array $form): string {
    $base = fb_project_root() . '/private_files/form-builder';
    if (function_exists('apply_filters')) $base = apply_filters('fb_files_base_dir', $base, $form);
    if (!is_string($base)) throw new RuntimeException('Invalid Form Builder storage filter result.');
    return rtrim($base, '/');
}

function fb_files_base_dir(array $form): string {
    return fb_normalize_storage_base(fb_storage_base_candidate($form));
}

function fb_prepare_files_base_dir(array $form): string {
    $projectRoot = fb_project_root();
    $candidate = fb_storage_base_candidate($form);
    $defaultParent = $projectRoot . '/private_files';
    if ($candidate === $defaultParent . '/form-builder' && !file_exists($defaultParent)) {
        if (!mkdir($defaultParent, 0750) && !is_dir($defaultParent)) {
            throw new RuntimeException('Unable to create the private files directory.');
        }
    }

    $base = fb_normalize_storage_base($candidate);
    if (!file_exists($base) && !mkdir($base, 0750) && !is_dir($base)) {
        throw new RuntimeException('Unable to create the Form Builder storage root.');
    }
    clearstatcache(true, $base);
    $stat = @lstat($base);
    $resolved = realpath($base);
    if (!is_array($stat) || (($stat['mode'] ?? 0) & 0170000) !== 0040000 || is_link($base)
        || $resolved === false || $resolved !== $base || !is_writable($resolved)) {
        throw new RuntimeException('Form Builder storage root is unavailable or not writable.');
    }
    return $resolved;
}

function fb_ensure_storage_directory(string $base, array $segments): string {
    $root = realpath($base);
    if ($root === false || !is_dir($root) || is_link($base)) throw new RuntimeException('Unsafe Form Builder storage root.');
    $path = $root;
    foreach ($segments as $segment) {
        if (!is_string($segment) || preg_match('/\A[a-zA-Z0-9._-]+\z/', $segment) !== 1 || $segment === '.' || $segment === '..') {
            throw new RuntimeException('Invalid Form Builder storage segment.');
        }
        $path .= DIRECTORY_SEPARATOR . $segment;
        if (!file_exists($path) && !mkdir($path, 0750)) throw new RuntimeException('Unable to create Form Builder storage directory.');
        $resolved = realpath($path);
        if ($resolved === false || $resolved !== $path || !is_dir($resolved) || is_link($path)
            || !str_starts_with($resolved, $root . DIRECTORY_SEPARATOR) || !is_writable($resolved)) {
            throw new RuntimeException('Unsafe Form Builder storage directory.');
        }
    }
    return $path;
}

function fb_remove_storage_tree(string $path): void {
    if (is_link($path)) throw new RuntimeException('Refusing symlink in Form Builder storage.');
    if (is_dir($path)) {
        foreach (new FilesystemIterator($path) as $entry) fb_remove_storage_tree($entry->getPathname());
        if (!rmdir($path)) throw new RuntimeException('Unable to remove Form Builder storage directory.');
    } elseif (is_file($path) && !unlink($path)) {
        throw new RuntimeException('Unable to remove Form Builder private file.');
    }
}

function fb_merge_storage_tree(string $source, string $destination): void {
    if (!is_dir($source) || is_link($source) || is_link($destination)) throw new RuntimeException('Unsafe Form Builder recovery directory.');
    if (!is_dir($destination) && !mkdir($destination, 0750)) throw new RuntimeException('Unable to create Form Builder recovery directory.');
    foreach (new FilesystemIterator($source) as $entry) {
        if ($entry->isLink()) throw new RuntimeException('Refusing symlink during Form Builder storage recovery.');
        $target = $destination . '/' . $entry->getFilename();
        if ($entry->isDir()) {
            fb_merge_storage_tree($entry->getPathname(), $target);
        } elseif (!file_exists($target)) {
            if (!rename($entry->getPathname(), $target)) throw new RuntimeException('Unable to recover Form Builder private file.');
        } elseif (!is_file($target) || !hash_equals((string)hash_file('sha256', $entry->getPathname()), (string)hash_file('sha256', $target)) || !unlink($entry->getPathname())) {
            throw new RuntimeException('Conflicting Form Builder private file during recovery.');
        }
    }
    if (!rmdir($source)) throw new RuntimeException('Unable to finish Form Builder storage recovery.');
}

function fb_recover_storage_trash(PDO $pdo, string $base, int $limit = 5, ?int $onlyFormId = null, bool $formLockHeld = false): void {
    $root = fb_normalize_storage_base($base);
    $trash = $root . '/.trash';
    if (!is_dir($trash) || is_link($trash)) return;
    $processed = 0;
    foreach (new FilesystemIterator($trash) as $entry) {
        if (!$entry->isDir() || $entry->isLink()) continue;
        $name = $entry->getFilename();
        if (preg_match('/\A(pending|ready)-(\d+)-[a-f0-9]{16}\z/', $name, $match) !== 1) continue;
        if ($onlyFormId !== null && (int)$match[2] !== $onlyFormId) continue;
        if ($processed++ >= max(1, $limit)) break;
        $path = $entry->getPathname();
        if ($match[1] === 'pending') {
            $formId = (int)$match[2];
            $mutationLock = $formLockHeld && $onlyFormId === $formId ? null : fb_acquire_form_mutation_lock($pdo, $formId, 1);
            try {
                $check = $pdo->prepare('SELECT 1 FROM fb_forms WHERE id = ? LIMIT 1');
                $check->execute([$formId]);
                if ($check->fetchColumn() !== false) {
                    $destination = $root . '/' . $match[2];
                    if (!file_exists($destination)) {
                        if (!rename($path, $destination)) throw new RuntimeException('Unable to restore pending Form Builder storage.');
                    } else {
                        fb_merge_storage_tree($path, $destination);
                    }
                    continue;
                }
                $ready = $trash . '/ready-' . $match[2] . '-' . substr($name, -16);
                if (!rename($path, $ready)) throw new RuntimeException('Unable to finalize pending Form Builder storage cleanup.');
                $path = $ready;
            } finally {
                if ($mutationLock !== null) fb_release_form_mutation_lock($pdo, $mutationLock);
            }
        }
        try {
            fb_remove_storage_tree($path);
        } catch (Throwable $error) {
            error_log('[form-builder] deferred storage cleanup failed: ' . $error->getMessage());
        }
    }
}

// ---------------- reCAPTCHA (global keys, per-form toggle) ----------------
function fb_recaptcha_keys(PDO $pdo, bool $fresh = false): array {
    if ($fresh) {
        $statement = $pdo->prepare('SELECT `key`,`value` FROM settings WHERE `key` IN (?,?)');
        $statement->execute([FB_RECAPTCHA_SITEKEY_KEY, FB_RECAPTCHA_SECRET_KEY]);
        $values = $statement->fetchAll(PDO::FETCH_KEY_PAIR) ?: [];
        return [
            'sitekey' => (string)($values[FB_RECAPTCHA_SITEKEY_KEY] ?? ''),
            'secret' => (string)($values[FB_RECAPTCHA_SECRET_KEY] ?? ''),
        ];
    }
    return [
        'sitekey' => (string)settings_get($pdo, FB_RECAPTCHA_SITEKEY_KEY, ''),
        'secret'  => (string)settings_get($pdo, FB_RECAPTCHA_SECRET_KEY, ''),
    ];
}

function fb_recaptcha_configured(PDO $pdo, bool $fresh = false): bool {
    $keys = fb_recaptcha_keys($pdo, $fresh);
    return $keys['sitekey'] !== '' && $keys['secret'] !== '';
}

function fb_acquire_recaptcha_config_lock(PDO $pdo, int $timeoutSeconds = 5): string {
    $database = (string)$pdo->query('SELECT DATABASE()')->fetchColumn();
    if ($database === '') throw new RuntimeException('No selected database for reCAPTCHA lock.');
    $name = 'fb:' . substr(hash('sha256', $database), 0, 20) . ':recaptcha';
    $statement = $pdo->prepare('SELECT GET_LOCK(?, ?)');
    $statement->execute([$name, max(0, min(30, $timeoutSeconds))]);
    if ((int)$statement->fetchColumn() !== 1) throw new UnexpectedValueException('reCAPTCHA settings are being changed in another session.');
    return $name;
}

function fb_release_recaptcha_config_lock(PDO $pdo, string $name): void {
    try {
        $statement = $pdo->prepare('SELECT RELEASE_LOCK(?)');
        $statement->execute([$name]);
    } catch (Throwable $error) {
        error_log('[form-builder] unable to release reCAPTCHA lock: ' . $error->getMessage());
    }
}

function fb_recaptcha_active_form_count(PDO $pdo): int {
    return (int)$pdo->query("SELECT COUNT(*) FROM fb_forms WHERE status = 'active' AND deleted_at IS NULL AND JSON_VALID(settings_json) AND JSON_UNQUOTE(JSON_EXTRACT(settings_json, '$.recaptcha')) = '1'")->fetchColumn();
}

function fb_recaptcha_verify(string $secret, string $token, string $remoteIp = ''): bool {
    $token = trim($token);
    if ($token === '') return false;
    $post = http_build_query(['secret' => $secret, 'response' => $token, 'remoteip' => $remoteIp]);
    $resp = null;
    if (function_exists('curl_init')) {
        $ch = curl_init('https://www.google.com/recaptcha/api/siteverify');
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, $post);
        curl_setopt($ch, CURLOPT_TIMEOUT, 10);
        $resp = curl_exec($ch);
        curl_close($ch);
    } else {
        $ctx = stream_context_create(['http' => ['method' => 'POST', 'header' => "Content-Type: application/x-www-form-urlencoded\r\n", 'content' => $post, 'timeout' => 10]]);
        $resp = @file_get_contents('https://www.google.com/recaptcha/api/siteverify', false, $ctx);
    }
    if (!is_string($resp) || $resp === '') return false;
    $j = json_decode($resp, true);
    return is_array($j) && !empty($j['success']);
}

// ---------------- Lifecycle ----------------
add_action('admin_init', function (): void {
    $pdo = $GLOBALS['pdo'] ?? null;
    if (!($pdo instanceof PDO)) return;
    fb_get_secret($pdo);
    fb_assert_schema($pdo);
    try {
        fb_recover_storage_trash($pdo, fb_files_base_dir([]));
    } catch (Throwable $error) {
        error_log('[form-builder] storage recovery failed: ' . $error->getMessage());
    }
});

// ---------------- Bin integration (soft-deleted fields/elements) ----------------
// Core bin hub calls apply_filters('bin_items', $items, $pdo, ...counts, $base).
add_filter('bin_items', function (array $items, $pdo = null, ...$rest): array {
    if (!($pdo instanceof PDO)) return $items;
    $uid = function_exists('current_user_id') ? (int)current_user_id() : 0;
    if ($uid <= 0 || !function_exists('user_can')
        || !user_can($pdo, $uid, 'plugin.form-builder.bin.manage')
        || !user_can($pdo, $uid, 'plugin.form-builder.forms.manage-any')) return $items;
    try {
        $cnt = (int)$pdo->query("SELECT COUNT(*) FROM `fb_fields` WHERE deleted_at IS NOT NULL AND type NOT IN ('row','col')")->fetchColumn();
        $cnt += (int)$pdo->query("SELECT COUNT(*) FROM `fb_forms` WHERE deleted_at IS NOT NULL")->fetchColumn();
    } catch (Throwable $e) {
        $cnt = 0;
    }
    $base = '';
    if ($rest) {
        $last = end($rest);
        $base = is_string($last) ? $last : '';
    }
    $items[] = [
        'key'   => 'form-builder',
        'title' => 'Bin Form Builder',
        'desc'  => 'Trash for deleted forms, fields & elements (restorable).',
        'count' => $cnt,
        'href'  => $base . '/?page=admin/bin/form-builder/index',
        'svg'   => 'list',
        'route' => 'admin/bin/form-builder/index',
    ];
    return $items;
}, 10);

add_action('plugin_uninstall', function (string $name): void {
    if ($name !== 'form-builder') return;
    $pdo = $GLOBALS['pdo'] ?? null;
    if (!($pdo instanceof PDO)) throw new RuntimeException('Database unavailable for Form Builder cleanup.');
    $candidate = fb_storage_base_candidate([]);
    if (file_exists($candidate) || is_link($candidate)) {
        $root = fb_normalize_storage_base($candidate);
        $expected = fb_normalize_storage_base($root);
        if ($expected !== $root || is_link($root)) {
            throw new RuntimeException('Refusing unsafe Form Builder storage cleanup.');
        }
        $remove = static function (string $path) use (&$remove): void {
            if (is_link($path)) throw new RuntimeException('Refusing symlink in Form Builder storage.');
            if (is_dir($path)) {
                foreach (new FilesystemIterator($path) as $entry) $remove($entry->getPathname());
                if (!rmdir($path)) throw new RuntimeException('Unable to remove Form Builder storage directory.');
            } elseif (!unlink($path)) throw new RuntimeException('Unable to remove Form Builder private file.');
        };
        $remove($root);
    }
    $pdo->exec('DROP TABLE IF EXISTS `fb_builder_drafts`');
    $pdo->exec('DROP TABLE IF EXISTS `fb_import_ledger`');
    $pdo->exec('DROP TABLE IF EXISTS `fb_submission_imports`');
    $pdo->exec('DROP TABLE IF EXISTS `fb_rate_limits`');
    $pdo->exec('DROP TABLE IF EXISTS `fb_submissions`');
    $pdo->exec('DROP TABLE IF EXISTS `fb_fields`');
    $pdo->exec('DROP TABLE IF EXISTS `fb_forms`');
    $deleteSettings = $pdo->prepare('DELETE FROM settings WHERE `key` IN (?,?,?)');
    if (!$deleteSettings->execute([FB_SECRET_KEY, FB_RECAPTCHA_SITEKEY_KEY, FB_RECAPTCHA_SECRET_KEY])) throw new RuntimeException('Unable to remove Form Builder settings.');
    unset($GLOBALS['__jy_settings_autoload_cache'][FB_SECRET_KEY], $GLOBALS['__jy_settings_autoload_cache'][FB_RECAPTCHA_SITEKEY_KEY], $GLOBALS['__jy_settings_autoload_cache'][FB_RECAPTCHA_SECRET_KEY]);
});

// ---------------- Shortcode: [form slug="..."] ----------------
require_once __DIR__ . '/includes/definitions.php';
require_once __DIR__ . '/includes/visual-drafts.php';
require_once __DIR__ . '/includes/submission-import.php';
require_once __DIR__ . '/includes/submission-export.php';
require_once __DIR__ . '/public/render.php';

if (function_exists('register_editor_reference_provider')) {
    register_editor_reference_provider('form-builder', static function (PDO $pdo, array $context): ?array {
        $surface = (string)($context['surface'] ?? '');
        if (!in_array($surface, ['content', 'theme_content'], true)
            || ($surface === 'content' && ($context['can_update'] ?? false) !== true)) return null;

        $uid = function_exists('current_user_id') ? (int)current_user_id() : 0;
        $contextActor = filter_var($context['actor_id'] ?? $uid, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($uid < 1 || $contextActor === false || $contextActor !== $uid
            || !function_exists('user_can')
            || !user_can($pdo, $uid, 'plugin.form-builder.workspace.access')) return null;

        $adminBase = '/' . trim((string)($context['admin_base_path'] ?? ''), '/');
        if ($adminBase === '/') return null;
        $canManageAny = user_can($pdo, $uid, 'plugin.form-builder.forms.manage-any');
        $roleSlugs = $canManageAny ? [] : fb_user_role_slugs($pdo, $uid);
        $columns = 'id, title, slug, status, created_by, access_json';
        $referencedSlugs = [];
        $content = (string)($context['content'] ?? '');
        $offset = 0;
        while (count($referencedSlugs) < 1000
            && preg_match('/\[form\s+slug=["\']([^"\']+)["\']\s*\]/', $content, $match, PREG_OFFSET_CAPTURE, $offset) === 1) {
            $matchedText = (string)$match[0][0];
            $offset = (int)$match[0][1] + max(1, strlen($matchedText));
            $slug = (string)$match[1][0];
            if (preg_match('/\A[a-z0-9][a-z0-9_-]{0,79}\z/', $slug) === 1) $referencedSlugs[$slug] = true;
        }

        $formsBySlug = [];
        foreach (array_chunk(array_keys($referencedSlugs), 200) as $slugChunk) {
            $placeholders = implode(',', array_fill(0, count($slugChunk), '?'));
            $statement = $pdo->prepare("SELECT {$columns} FROM `fb_forms` WHERE deleted_at IS NULL AND slug IN ({$placeholders})");
            $statement->execute($slugChunk);
            foreach ($statement->fetchAll(PDO::FETCH_ASSOC) ?: [] as $form) {
                $formsBySlug[(string)$form['slug']] = $form;
            }
        }

        $entries = [];
        $appendEntry = static function (array $form) use (&$entries, $uid, $canManageAny, $roleSlugs, $adminBase): void {
            if (count($entries) >= 1000 || !fb_form_access_granted($form, $uid, $canManageAny, $roleSlugs)) return;
            $slug = (string)($form['slug'] ?? '');
            if (isset($entries[$slug]) || preg_match('/\A[a-z0-9][a-z0-9_-]{0,79}\z/', $slug) !== 1) return;
            $title = trim((string)($form['title'] ?? ''));
            $archived = ($form['status'] ?? '') === 'archived';
            $entries[$slug] = [
                'title' => $title !== '' ? $title : $slug,
                'source' => 'Form Builder',
                'action_label' => function_exists('__') ? __($archived ? 'Open archive' : 'Open editor') : ($archived ? 'Open archive' : 'Open editor'),
                'url' => $adminBase . '/?' . http_build_query($archived
                    ? ['page'=>'admin/tools/form-builder','scope'=>'archived']
                    : ['page'=>'admin/tools/form-builder/editor','id'=>(int)$form['id']]),
            ];
        };
        foreach (array_keys($referencedSlugs) as $slug) {
            if (isset($formsBySlug[$slug])) $appendEntry($formsBySlug[$slug]);
        }

        if (count($entries) < 1000) {
            $beforeId = PHP_INT_MAX;
            $scanned = 0;
            while (count($entries) < 1000 && $scanned < 5000) {
                $batchSize = min(250, 5000 - $scanned);
                $statement = $pdo->prepare("SELECT {$columns} FROM `fb_forms` WHERE deleted_at IS NULL AND id < ? ORDER BY id DESC LIMIT {$batchSize}");
                $statement->execute([$beforeId]);
                $batch = $statement->fetchAll(PDO::FETCH_ASSOC) ?: [];
                if ($batch === []) break;
                $scanned += count($batch);
                foreach ($batch as $form) {
                    $appendEntry($form);
                    $beforeId = min($beforeId, (int)$form['id']);
                }
            }
        }
        if ($entries === []) return null;

        return [
            'syntax' => 'shortcode',
            'shortcode' => 'form',
            'attribute' => 'slug',
            'label' => 'Form Builder',
            'value_pattern' => '^[a-z0-9][a-z0-9_-]{0,79}$',
            'normalize' => 'exact',
            'trim' => false,
            'max_bytes' => 80,
            'entries' => $entries,
        ];
    });
}

if (function_exists('register_theme_section')) {
    register_theme_section('form-builder', [
        'label' => 'Form Builder',
        'description' => 'Render a published form by slug.',
        'defaults' => ['slug' => ''],
        'fallback' => static function (array $attrs, array $context, ?PDO $database): string {
            $slug = is_string($attrs['slug'] ?? null) ? $attrs['slug'] : '';
            if (!$database instanceof PDO || preg_match('/\A[a-z0-9][a-z0-9_-]{0,79}\z/', $slug) !== 1) return '';
            return fb_render_embed($database, $slug);
        },
    ]);
}

add_filter('theme_zone_widget_types', static function (array $types): array {
    $types['tz_form_builder'] = ['label'=>'Form Builder','desc'=>'Embed a public form by slug.','default_config'=>['slug'=>'']];
    return $types;
});
add_filter('theme_zone_render_widget', static function (string $html, string $type, array $config, PDO $pdo): string {
    if ($type !== 'tz_form_builder') return $html;
    $slug = is_string($config['slug'] ?? null) ? $config['slug'] : '';
    if (preg_match('/\A[a-z0-9][a-z0-9_-]{0,79}\z/', $slug) !== 1) return '';
    return fb_render_embed($pdo, $slug);
}, 20);

add_filter('post_content', function (string $html, array $post = []): string {
    if (strpos($html, '[form ') === false && strpos($html, '[form]') === false) {
        return $html;
    }
    return preg_replace_callback('/\[form\s+slug=["\']([^"\']+)["\']\s*\]/', static function (array $m): string {
        $pdo = $GLOBALS['pdo'] ?? null;
        if (!($pdo instanceof PDO) || !function_exists('fb_render_form')) return '';
        fb_assert_schema($pdo);
        return fb_render_embed($pdo, $m[1]);
    }, $html) ?? $html;
});
